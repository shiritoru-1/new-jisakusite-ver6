/* しりとる 日英切替・ホワイト/ダーク切替・フッター
   - 初期値は日本語・ホワイト（OS設定には引っ張られない）
   - 選択は localStorage（shr-lang / shr-theme）と cookie の両方に保持
     （cookie は path=/ で全ページ共通。www 有無でも切れないよう
       shiritoru.com 配下では domain=.shiritoru.com で書く）
   - 英訳は js/i18n-en.js の辞書でテキストノードを差し替える方式。
     辞書に無い文字列は日本語のまま残る。
   - 切替時は window に 'shr:langchange' / 'shr:themechange' を投げる
     （カウンターやブログが文言を追従させるために使う） */
(function () {
  'use strict';

  var LANG_KEY = 'shr-lang';
  var THEME_KEY = 'shr-theme';

  function readCookie(key) {
    var m = document.cookie.match(new RegExp('(?:^|; )' + key + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : null;
  }

  function writeCookie(key, val) {
    var c = key + '=' + encodeURIComponent(val) +
      '; path=/; max-age=' + (60 * 60 * 24 * 365) + '; SameSite=Lax';
    if (/(^|\.)shiritoru\.com$/.test(location.hostname)) {
      c += '; domain=.shiritoru.com';
    }
    if (location.protocol === 'https:') c += '; Secure';
    document.cookie = c;
  }

  /* 読みは cookie → localStorage の順（どちらか生きていれば拾う）。
     書きは両方へ。片方が消えても・読めなくても選択が残るようにする。 */
  function store(key, val) {
    if (val === undefined) {
      var v = null;
      try { v = readCookie(key); } catch (e) { /* cookie不可でも続行 */ }
      if (v === null) {
        try { v = localStorage.getItem(key); } catch (e) { v = null; }
      }
      return v;
    }
    try { writeCookie(key, val); } catch (e) { /* 続行 */ }
    try { localStorage.setItem(key, val); } catch (e) { /* 続行 */ }
    return val;
  }

  var lang = store(LANG_KEY) === 'en' ? 'en' : 'ja';
  var theme = store(THEME_KEY) === 'dark' ? 'dark' : 'light';

  /* 読み込み元の場所からサイトのルートを作る（フッターのリンク用） */
  var script = document.currentScript;
  var root = script && script.src
    ? script.src.replace(/js\/site-controls\.js.*$/, '')
    : './';

  /* ===== 辞書（空白を詰めたキーで引けるようにする） ===== */
  function norm(s) { return s.replace(/\s+/g, ' ').trim(); }
  var dict = {};
  [window.SHR_I18N_EN || {}, window.SHR_I18N_100Q || {}].forEach(function (src) {
    Object.keys(src).forEach(function (k) { dict[norm(k)] = src[k]; });
  });

  /* 数字が混ざる文言はパターンで */
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
                'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var patterns = [
    [/^(\d+)アクセス$/, function (m) { return Number(m[1]).toLocaleString('en-US') + ' visits'; }],
    [/^(\d{4})年(\d{2})月(\d{2})日$/, function (m) {
      return MONTHS[Number(m[2]) - 1] + ' ' + Number(m[3]) + ', ' + m[1];
    }],
    [/^(\d{4})年\?\?月\?\?日$/, function (m) { return m[1] + '-??-??'; }],
    [/^←(\d+)アクセスまでの達成率$/, function (m) {
      return '← progress to ' + Number(m[1]).toLocaleString('en-US') + ' visits';
    }],
    [/^(\d+)番目$/, function (m) { return 'No. ' + m[1]; }],
    [/^前のページ（(.+)）$/, function (m) { return 'Previous page (' + m[1] + ')'; }],
    [/^次のページ（(.+)）$/, function (m) { return 'Next page (' + m[1] + ')'; }]
  ];

  function translate(s) {
    var key = norm(s);
    if (Object.prototype.hasOwnProperty.call(dict, key)) return dict[key];
    for (var i = 0; i < patterns.length; i++) {
      var m = key.match(patterns[i][0]);
      if (m) return patterns[i][1](m);
    }
    return null;
  }

  /* ===== テキストノードと属性の差し替え（原文を覚えておいて戻せるように） ===== */
  var origText = new WeakMap();
  var origAttr = new WeakMap();
  var ATTRS = ['alt', 'title', 'aria-label', 'placeholder'];
  var applying = false;

  function skipNode(node) {
    var el = node.parentElement;
    if (!el) return true;
    if (el.closest('script, style, textarea, .shr-controls, .shr-counter__digits')) return true;
    return false;
  }

  function applyText(node) {
    if (skipNode(node)) return;
    if (!origText.has(node)) origText.set(node, node.nodeValue);
    var orig = origText.get(node);
    if (lang === 'ja') {
      if (node.nodeValue !== orig) node.nodeValue = orig;
      return;
    }
    var en = translate(orig);
    if (en === null) return;
    var lead = orig.match(/^\s*/)[0];
    var trail = orig.match(/\s*$/)[0];
    var next = lead + en + trail;
    if (node.nodeValue !== next) node.nodeValue = next;
  }

  function applyAttrs(el) {
    if (el.closest && el.closest('.shr-controls')) return;
    var saved = origAttr.get(el) || {};
    ATTRS.forEach(function (name) {
      if (!el.hasAttribute(name)) return;
      if (!(name in saved)) saved[name] = el.getAttribute(name);
      /* サイドバー/カウンター等が後から付け替えたラベルは新しい原文として拾う
         （初回値へ巻き戻さない）。現在値が保存原文の英訳ならそのまま。 */
      var cur = el.getAttribute(name);
      if (cur !== saved[name] && cur !== translate(saved[name])) {
        saved[name] = cur;
      }
      var orig = saved[name];
      if (lang === 'ja') {
        if (el.getAttribute(name) !== orig) el.setAttribute(name, orig);
      } else {
        var en = translate(orig);
        if (en !== null && el.getAttribute(name) !== en) el.setAttribute(name, en);
      }
    });
    origAttr.set(el, saved);
  }

  function applyI18n(rootEl) {
    applying = true;
    var walker = document.createTreeWalker(rootEl, NodeFilter.SHOW_TEXT);
    var nodes = [];
    while (walker.nextNode()) nodes.push(walker.currentNode);
    nodes.forEach(applyText);
    if (rootEl.querySelectorAll) {
      rootEl.querySelectorAll('[alt], [title], [aria-label], [placeholder]')
        .forEach(applyAttrs);
    }
    if (rootEl.nodeType === 1) applyAttrs(rootEl);
    applying = false;
  }

  /* 後から増えるDOM（サイドバー・ブログ・カウンター等）にも追従する */
  var pending = false;
  var observer = new MutationObserver(function (mutations) {
    if (applying || pending) return;
    pending = true;
    requestAnimationFrame(function () {
      pending = false;
      mutations.forEach(function (mu) {
        mu.addedNodes.forEach(function (n) {
          if (n.nodeType === 3) applyText(n);
          else if (n.nodeType === 1) applyI18n(n);
        });
        if (mu.type === 'attributes' && mu.target.nodeType === 1) applyAttrs(mu.target);
      });
    });
  });

  /* ===== 切替UIとフッター =====
     置き場所はサイドバーの中。
     - 開いたパネル: メニューの下に「EN / 日本語」「ホワイト / ダーク」の
       2行。現在の選択に下線（メニューの現在地表示と同じ言語）。
     - 閉じたレール: 一番下に小さな「EN」と白黒半分の丸だけ置く。
       メニューを開かなくても切替の存在が分かり、そのまま押せる。
     サイドバーが無いページ（kansya等）では左下に小さく固定する。 */
  var UI = {
    ja: { langLabel: 'Switch to English', themeLabel: 'テーマを切り替える' },
    en: { langLabel: '日本語に切り替える', themeLabel: 'Switch theme' }
  };

  function refreshButtons() {
    var t = UI[lang];
    document.querySelectorAll('[data-shr-set-lang]').forEach(function (b) {
      var on = b.getAttribute('data-shr-set-lang') === lang;
      b.classList.toggle('is-current', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    document.querySelectorAll('[data-shr-set-theme]').forEach(function (b) {
      var val = b.getAttribute('data-shr-set-theme');
      var on = val === theme;
      b.classList.toggle('is-current', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.textContent = lang === 'en'
        ? (val === 'dark' ? 'Dark' : 'White')
        : (val === 'dark' ? 'ダーク' : 'ホワイト');
    });
    document.querySelectorAll('[data-shr-toggle-lang]').forEach(function (b) {
      b.textContent = lang === 'en' ? 'JA' : 'EN';
      b.setAttribute('aria-label', t.langLabel);
    });
    document.querySelectorAll('[data-shr-toggle-theme]').forEach(function (b) {
      b.setAttribute('aria-label', t.themeLabel);
      b.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
    });
  }

  function optionBtn(attr, value, text, onClick) {
    var b = document.createElement('button');
    b.type = 'button';
    b.setAttribute(attr, value);
    b.textContent = text;
    b.addEventListener('click', onClick);
    return b;
  }

  function sep() {
    var s = document.createElement('span');
    s.className = 'shr-controls__sep';
    s.textContent = ' / ';
    return s;
  }

  /* パネル用: 選択肢を並べた2行 */
  function buildPanelControls() {
    var box = document.createElement('div');
    box.className = 'shr-controls shr-controls--panel';
    var langRow = document.createElement('p');
    langRow.className = 'shr-controls__row';
    langRow.appendChild(optionBtn('data-shr-set-lang', 'en', 'EN',
      function () { setLang('en'); }));
    langRow.appendChild(sep());
    langRow.appendChild(optionBtn('data-shr-set-lang', 'ja', '日本語',
      function () { setLang('ja'); }));
    var themeRow = document.createElement('p');
    themeRow.className = 'shr-controls__row';
    themeRow.appendChild(optionBtn('data-shr-set-theme', 'light', 'ホワイト',
      function () { setTheme('light'); }));
    themeRow.appendChild(sep());
    themeRow.appendChild(optionBtn('data-shr-set-theme', 'dark', 'ダーク',
      function () { setTheme('dark'); }));
    box.appendChild(langRow);
    box.appendChild(themeRow);
    return box;
  }

  /* レール用: 「EN」と白黒の丸 */
  function buildRailControls() {
    var box = document.createElement('div');
    box.className = 'shr-controls shr-controls--rail';
    var langBtn = document.createElement('button');
    langBtn.type = 'button';
    langBtn.className = 'shr-controls__lang';
    langBtn.setAttribute('data-shr-toggle-lang', '');
    langBtn.addEventListener('click', function () {
      setLang(lang === 'en' ? 'ja' : 'en');
    });
    var themeBtn = document.createElement('button');
    themeBtn.type = 'button';
    themeBtn.className = 'shr-controls__theme';
    themeBtn.setAttribute('data-shr-toggle-theme', '');
    var dot = document.createElement('span');
    dot.setAttribute('aria-hidden', 'true');
    themeBtn.appendChild(dot);
    themeBtn.addEventListener('click', function () {
      setTheme(theme === 'dark' ? 'light' : 'dark');
    });
    box.appendChild(langBtn);
    box.appendChild(themeBtn);
    return box;
  }

  function buildControls() {
    var sidebar = document.querySelector('.shr-sidebar');
    if (sidebar) {
      var rail = sidebar.querySelector('.shr-rail');
      var panel = sidebar.querySelector('.shr-panel');
      if (rail) rail.appendChild(buildRailControls());
      if (panel) {
        /* SNSの下・著作権の上に入れる */
        var foot = panel.querySelector('.shr-footer');
        panel.insertBefore(buildPanelControls(), foot || null);
      }
      refreshButtons();
      return true;
    }
    return false;
  }

  /* サイドバーが無いページ用（kansya等）: 左下に小さく */
  function buildFallbackControls() {
    var box = buildPanelControls();
    box.classList.add('shr-controls--fallback');
    document.body.appendChild(box);
    refreshButtons();
  }

  function placeControls() {
    if (buildControls()) return;
    /* サイドバーのスクリプトがあるページでは生成を少し待つ */
    if (!document.querySelector('script[src*="shr-sidebar"]')) {
      buildFallbackControls();
      return;
    }
    var tries = 0;
    var timer = setInterval(function () {
      tries++;
      if (buildControls() || tries >= 40) {
        clearInterval(timer);
        if (tries >= 40 && !document.querySelector('.shr-controls')) {
          buildFallbackControls();
        }
      }
    }, 50);
  }

  function buildFooter() {
    var host = document.querySelector('.mainpage-margin');
    if (!host || host.querySelector('.shr-site-footer')) return;
    var links = [
      ['ホーム', 'index.html'],
      ['About', 'about/index.html'],
      ['BBS', 'bbs-programs-main/index.html'],
      ['Blog', 'blog/index.html'],
      ['100Q', '100Q/index.html'],
      ['その他', 'sonota/index.html'],
      ['相互リンク', 'sougo/index.html']
    ];
    var footer = document.createElement('footer');
    footer.className = 'shr-site-footer';
    var name = document.createElement('p');
    name.className = 'shr-site-footer__name';
    var nameLink = document.createElement('a');
    nameLink.href = root + 'index.html';
    nameLink.textContent = 'しりとるのホームページ';
    name.appendChild(nameLink);
    var nav = document.createElement('nav');
    nav.setAttribute('aria-label', 'フッター');
    var ul = document.createElement('ul');
    links.forEach(function (pair) {
      var li = document.createElement('li');
      var a = document.createElement('a');
      a.href = root + pair[1];
      a.textContent = pair[0];
      li.appendChild(a);
      ul.appendChild(li);
    });
    nav.appendChild(ul);
    var copy = document.createElement('p');
    copy.className = 'shr-site-footer__copy';
    copy.textContent = '© ' + new Date().getFullYear() + ' shiritoru';
    footer.appendChild(name);
    footer.appendChild(nav);
    footer.appendChild(copy);
    host.appendChild(footer);
  }

  /* ===== 適用 ===== */
  function setLang(next) {
    lang = next;
    store(LANG_KEY, lang);
    document.documentElement.lang = lang;
    refreshButtons();
    applyI18n(document.body);
    /* title は body の外なので個別に */
    var title = document.querySelector('title');
    if (title && title.firstChild) applyText(title.firstChild);
    window.dispatchEvent(new CustomEvent('shr:langchange', { detail: { lang: lang } }));
  }

  function setTheme(next) {
    theme = next;
    store(THEME_KEY, theme);
    document.documentElement.setAttribute('data-theme', theme);
    refreshButtons();
    window.dispatchEvent(new CustomEvent('shr:themechange', { detail: { theme: theme } }));
  }

  function init() {
    /* 片方にしか残っていない選択を、もう片方にも書き戻して揃える */
    store(LANG_KEY, lang);
    store(THEME_KEY, theme);
    document.documentElement.setAttribute('data-theme', theme);
    document.documentElement.lang = lang;
    placeControls();
    buildFooter();
    applyI18n(document.body);
    var title = document.querySelector('title');
    if (title && title.firstChild) applyText(title.firstChild);
    observer.observe(document.body, {
      childList: true, subtree: true,
      attributes: true, attributeFilter: ATTRS
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
