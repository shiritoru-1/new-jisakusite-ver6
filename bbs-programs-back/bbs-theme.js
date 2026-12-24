/* BBS内部（index.php / admin.php）の日英・ホワイト/ダーク追従
   - サイト共通の選択（shr-lang / shr-theme、cookie → localStorage の順で読む。
     初期値は日本語・ホワイトで OS 設定には引っ張られない）に合わせる。
     表示前の data-theme / lang 適用は各ページ head の初期化スクリプトが担当し、
     ここでは英訳の差し替えと、親ページで切り替えたときの追従を受け持つ。
   - 英訳は辞書＋パターンで UI のテキストノード / placeholder / aria-label /
     title / alt を差し替える方式（js/site-controls.js と同じ考え方）。
     投稿内容（.body / .name）は対象外。原文を覚えておくので日本語に戻せる。
   - 動的に生成される文言（返信ボタン、送信中…、通知ボタン、管理画面の
     絞り込み表示など）は MutationObserver で拾う。alert / confirm は
     呼び出し時に訳す。サーバー側のフラッシュ / 例外メッセージも
     表示された文字列をパターンで訳す（lib.php は変更しない）。
   - 親ページ（iframe の外）で切り替えた場合、localStorage は storage
     イベントで届くが cookie にはイベントが無い（www 有無でオリジンが
     違うと storage イベントも届かない）ため、focus / visibilitychange /
     pageshow と 1 秒間隔の確認でも追従する。 */
(function () {
  'use strict';

  var LANG_KEY = 'shr-lang';
  var THEME_KEY = 'shr-theme';

  function readCookie(key) {
    var m = document.cookie.match(new RegExp('(?:^|; )' + key + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : null;
  }

  /* 読みは cookie → localStorage の順（head 初期化・site-controls と同じ）。
     BBS 側には切替 UI が無いので、ここでは書き戻さない。 */
  function readPref(key) {
    var v = null;
    try { v = readCookie(key); } catch (e) { /* cookie不可でも続行 */ }
    if (v === null) {
      try { v = localStorage.getItem(key); } catch (e) { v = null; }
    }
    return v;
  }

  var lang = readPref(LANG_KEY) === 'en' ? 'en' : 'ja';
  var theme = readPref(THEME_KEY) === 'dark' ? 'dark' : 'light';

  /* ===== 英訳辞書（キーは日本語の原文。空白は1つに詰めて照合する） ===== */
  var DICT = {
    /* --- index.php --- */
    'ようこそBBS(掲示板)へ！': 'Welcome to the BBS (bulletin board)!',
    'キリ番踏んだりしたらここに書き込んでね～':
      'If you hit a kiriban (a round-number visit), post about it here~',
    'それとまじでなんでもないことでいいんで書き込んでいってください。中の人が喜びます！':
      'And seriously, post anything at all, even if it is nothing. It makes the person behind this site happy!',
    '本当によろしくです。「ども」とかだけでもいいんで！！':
      'Really, please. Even just a "hey" is fine!!',
    '通知をオンにする': 'Turn on notifications',
    '通知をオフにする': 'Turn off notifications',
    '通知設定（別タブで開く）': 'Notification settings (opens in a new tab)',
    'ブラウザの設定で通知を許可してください':
      'Please allow notifications in your browser settings.',
    '通知の設定に失敗しました': 'Failed to change the notification settings.',
    '名無しさん': 'Anonymous',
    '名前': 'Name',
    '本文': 'Message',
    '添付画像のプレビュー': 'Preview of the attached image',
    '画像（任意・1枚まで）': 'Image (optional, one only)',
    '書き込む': 'Post',
    '送信中…': 'Posting…',
    '返信': 'Reply',
    'まだ書き込みはありません。': 'No posts yet.',
    '管理者': 'Admin',
    '投稿画像': 'Posted image',
    '※容量管理のため画像を削除しました':
      '* Image removed to save storage space',
    '過去の書き込みも表示': 'Show older posts too',
    '最新の書き込みだけ表示': 'Show only the latest posts',
    '書き込みました': 'Posted.',
    '投稿を受け付けられませんでした。ページを再読み込みして、少し待ってから書き込んでください':
      'Your post could not be accepted. Please reload the page, wait a moment, and try again.',

    /* --- admin.php（ログイン含む） --- */
    'BBS 管理': 'BBS Admin',
    'BBS 管理画面': 'BBS Admin',
    '管理用パスワード': 'Admin password',
    'ログイン': 'Log in',
    'パスワードが違います': 'Incorrect password.',
    '掲示板を開く': 'Open the BBS',
    'ログアウト': 'Log out',
    '状況': 'Status',
    '投稿': 'Posts',
    '画像': 'Images',
    '通知登録': 'Notification subscribers',
    '画像の容量': 'Image storage',
    '（': ' (',
    '%）': '%)',
    '今すぐ容量チェック': 'Run storage check now',
    'テスト通知を送る': 'Send a test notification',
    '管理者として書き込む': 'Post as admin',
    '名前（省略で「名無しさん」）': 'Name (blank = "Anonymous")',
    '本文（Ctrl / ⌘ + Enter で送信）': 'Message (Ctrl / ⌘ + Enter to post)',
    '書き込み一覧（新しい順）': 'Posts (newest first)',
    '名前・本文・IDで検索': 'Search by name, message, or ID',
    'すべて': 'All',
    '画像あり': 'With image',
    '書き込みはまだありません。': 'No posts yet.',
    '選択': 'Select',
    'このIDの投稿だけ表示': 'Show only posts with this ID',
    '画像は削除済み': 'Image removed',
    'クリックで全文表示': 'Click to show the full text',
    '削除': 'Delete',
    '件選択中': ' selected',
    '表示中をすべて選択': 'Select all shown',
    'まとめて削除': 'Delete selected',
    '管理者として書き込みました': 'Posted as admin.',
    '投稿を削除しました': 'Post deleted.',
    '投稿が見つかりませんでした': 'Post not found.',
    'テスト通知を送信しました': 'Test notification sent.',
    '不正なリクエストです': 'Invalid request.',

    /* --- lib.php の BbsException（表示時にここで訳す） --- */
    '画像を処理できませんでした': 'Could not process the image.',
    '画像のアップロードに失敗しました（サイズが大きすぎる可能性があります）':
      'Image upload failed (the file may be too large).',
    '画像は20MB以下にしてください': 'Please keep images under 20 MB.',
    '画像ファイルではありません': 'That is not an image file.',
    '対応していない形式です（JPEG・PNG・GIFのみ）':
      'Unsupported format (JPEG, PNG, or GIF only).',
    '画像の保存に失敗しました': 'Failed to save the image.',
    '名前が長すぎます': 'Name is too long.',
    '本文を入力してください': 'Please enter a message.',
    '本文が長すぎます': 'Message is too long.'
  };

  /* 数字などが混ざる文言はパターンで */
  var PATTERNS = [
    [/^連続投稿の制限中です。あと(\d+)秒待ってから書き込んでください$/,
      function (m) {
        return 'You are posting too fast. Please wait ' + m[1] +
          (m[1] === '1' ? ' more second' : ' more seconds') +
          ' before posting again.';
      }],
    [/^ログインの失敗が続いたため、約(\d+)分後にもう一度お試しください$/,
      function (m) {
        return 'Too many failed login attempts. Please try again in about ' +
          m[1] + (m[1] === '1' ? ' minute.' : ' minutes.');
      }],
    [/^(\d+)件の投稿を削除しました$/,
      function (m) {
        return 'Deleted ' + m[1] + (m[1] === '1' ? ' post.' : ' posts.');
      }],
    [/^容量チェックを実行しました（削除した画像: (\d+)件）$/,
      function (m) {
        return 'Storage check done (images deleted: ' + m[1] + ').';
      }],
    [/^(?:ID:(\S+) で絞り込み中（もう一度押すと解除）\s*)?(\d+) \/ (\d+) 件を表示$/,
      function (m) {
        return (m[1] ? 'Filtered by ID:' + m[1] +
            ' (press again to clear)  ' : '') +
          'Showing ' + m[2] + ' of ' + m[3];
      }],
    [/^(\d+)件選択中$/,
      function (m) { return m[1] + ' selected'; }],
    [/^#(\d+) を削除しますか？$/,
      function (m) { return 'Delete #' + m[1] + '?'; }],
    [/^(\d+)件の投稿を削除します。元に戻せません。よろしいですか？$/,
      function (m) {
        return 'Delete ' + m[1] + (m[1] === '1' ? ' post' : ' posts') +
          '? This cannot be undone.';
      }]
  ];

  function norm(s) { return s.replace(/\s+/g, ' ').trim(); }

  function translate(s) {
    var key = norm(s);
    if (Object.prototype.hasOwnProperty.call(DICT, key)) return DICT[key];
    for (var i = 0; i < PATTERNS.length; i++) {
      var m = key.match(PATTERNS[i][0]);
      if (m) return PATTERNS[i][1](m);
    }
    return null;
  }

  /* ===== テキストノードと属性の差し替え（原文を覚えておいて戻せるように） ===== */
  var origText = new WeakMap();   /* node -> 日本語の原文 */
  var appliedText = new WeakMap(); /* node -> 自分が最後に書いた値 */
  var origAttr = new WeakMap();   /* el -> {属性名: 日本語の原文} */
  var appliedAttr = new WeakMap(); /* el -> {属性名: 自分が最後に書いた値} */
  var ATTRS = ['alt', 'title', 'aria-label', 'placeholder'];
  var applying = false;

  /* 投稿内容（名前・本文）と入力中の欄は訳さない */
  function skipNode(node) {
    var el = node.parentElement;
    if (!el) return true;
    return !!el.closest('script, style, textarea, .body, .name, [data-bbs-no-i18n]');
  }

  function applyText(node) {
    if (skipNode(node)) return;
    /* 外部（ページ側スクリプト）が新しい文言を書いたら、それを原文として覚え直す */
    if (!origText.has(node) || node.nodeValue !== appliedText.get(node)) {
      origText.set(node, node.nodeValue);
    }
    var orig = origText.get(node);
    var next = orig;
    if (lang === 'en') {
      var en = translate(orig);
      if (en !== null) {
        next = orig.match(/^\s*/)[0] + en + orig.match(/\s*$/)[0];
      }
    }
    appliedText.set(node, next);
    if (node.nodeValue !== next) node.nodeValue = next;
  }

  function applyAttrs(el) {
    if (!el.hasAttribute) return;
    /* 投稿内容の中の属性は訳さない。ただし .body 自身の title
       （管理画面の「クリックで全文表示」）は UI 文言なので訳す */
    var host = el.closest && el.closest('.body, .name, [data-bbs-no-i18n]');
    if (host && !(host === el && el.classList.contains('body'))) return;
    var saved = origAttr.get(el) || {};
    var applied = appliedAttr.get(el) || {};
    ATTRS.forEach(function (name) {
      if (!el.hasAttribute(name)) return;
      var cur = el.getAttribute(name);
      if (!(name in saved) || cur !== applied[name]) saved[name] = cur;
      var orig = saved[name];
      var next = orig;
      if (lang === 'en') {
        var en = translate(orig);
        if (en !== null) next = en;
      }
      applied[name] = next;
      if (cur !== next) el.setAttribute(name, next);
    });
    origAttr.set(el, saved);
    appliedAttr.set(el, applied);
  }

  function applyI18n(rootEl) {
    if (!rootEl) return;
    applying = true;
    try {
      if (rootEl.nodeType === 3) { applyText(rootEl); return; }
      var walker = document.createTreeWalker(rootEl, NodeFilter.SHOW_TEXT);
      var nodes = [];
      while (walker.nextNode()) nodes.push(walker.currentNode);
      nodes.forEach(applyText);
      if (rootEl.querySelectorAll) {
        rootEl.querySelectorAll('[alt], [title], [aria-label], [placeholder]')
          .forEach(applyAttrs);
      }
      if (rootEl.nodeType === 1) applyAttrs(rootEl);
    } finally {
      applying = false;
    }
  }

  function applyAll() {
    document.documentElement.lang = lang;
    document.documentElement.setAttribute('data-theme', theme);
    applyI18n(document.body);
    /* title は body の外なので個別に */
    var title = document.querySelector('title');
    if (title && title.firstChild) {
      applying = true;
      try { applyText(title.firstChild); } finally { applying = false; }
    }
  }

  /* 後から増える・書き換わる文言（返信ボタン、通知ボタン、絞り込み表示等） */
  var observer = null;
  function observe() {
    if (observer || !document.body) return;
    observer = new MutationObserver(function (mutations) {
      if (applying) return;
      mutations.forEach(function (mu) {
        if (mu.type === 'characterData') {
          if (mu.target.nodeValue !== appliedText.get(mu.target)) {
            applyI18n(mu.target);
          }
        } else if (mu.type === 'attributes') {
          applyI18n(mu.target);
        } else {
          mu.addedNodes.forEach(function (n) {
            if (n.nodeType === 3 || n.nodeType === 1) applyI18n(n);
          });
        }
      });
    });
    observer.observe(document.body, {
      childList: true, subtree: true, characterData: true,
      attributes: true, attributeFilter: ATTRS
    });
  }

  /* alert / confirm は呼び出し時の言語で訳す */
  var nativeAlert = window.alert;
  var nativeConfirm = window.confirm;
  window.alert = function (msg) {
    var s = String(msg);
    if (lang === 'en') s = translate(s) || s;
    return nativeAlert.call(window, s);
  };
  window.confirm = function (msg) {
    var s = String(msg);
    if (lang === 'en') s = translate(s) || s;
    return nativeConfirm.call(window, s);
  };

  /* ===== 親ページ等での切替に追従する ===== */
  function syncFromStore() {
    var nextLang = readPref(LANG_KEY) === 'en' ? 'en' : 'ja';
    var nextTheme = readPref(THEME_KEY) === 'dark' ? 'dark' : 'light';
    if (nextLang === lang && nextTheme === theme) return;
    lang = nextLang;
    theme = nextTheme;
    applyAll();
  }

  window.addEventListener('storage', function (e) {
    if (!e.key || e.key === LANG_KEY || e.key === THEME_KEY) syncFromStore();
  });
  window.addEventListener('focus', syncFromStore);
  window.addEventListener('pageshow', syncFromStore);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) syncFromStore();
  });
  /* cookie にはイベントが無いので定期確認でも拾う（読むだけの軽い確認） */
  setInterval(syncFromStore, 1000);

  function init() {
    applyAll();
    observe();
  }

  /* ページ側スクリプトや検証用に最小限だけ公開する */
  window.BBS_I18N = {
    get lang() { return lang; },
    get theme() { return theme; },
    t: function (ja) {
      return lang === 'en' ? (translate(ja) || ja) : ja;
    },
    sync: syncFromStore
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
