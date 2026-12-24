/* しりとる GitHubプッシュ状況
   トップページの「さいきんの更新」に、このサイトのリポジトリへの
   直近5件のコミットを公開GitHub APIから取得して表示する。
   - トークンは使わない（公開リポジトリの読み取りだけ）
   - localStorageに10分キャッシュし、取得に失敗したら古いキャッシュを出す
   - コミットメッセージ等は textContent で入れる（HTMLとして解釈させない）
   - 画面文言は document.documentElement.lang で日英を出し分け、
     言語切替（shr:langchange と lang属性の変化）に追従する。
     コミットメッセージ自体は翻訳しない。 */
(function () {
  'use strict';

  var API_URL = 'https://api.github.com/repos/shiritoru-1/new-jisakusite-ver6/commits?per_page=5';
  var REPO_URL = 'https://github.com/shiritoru-1/new-jisakusite-ver6';
  var CACHE_KEY = 'shr-github-commits-v1';
  var CACHE_TTL_MS = 10 * 60 * 1000;

  var host = document.querySelector('[data-shr-github]');
  if (!host) return;
  var body = host.querySelector('[data-shr-github-body]');
  if (!body) return;

  function lang() {
    return document.documentElement.lang === 'en' ? 'en' : 'ja';
  }

  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
                'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var TEXT = {
    ja: {
      loading: 'GitHubから読み込み中…',
      error: 'いまGitHubから取得できませんでした。少し待って再読み込みしてみてください。',
      latest: function (rel, date) { return 'さいごのプッシュは' + rel + '（' + date + '）'; },
      justNow: 'たった今',
      minutesAgo: function (n) { return n + '分前'; },
      hoursAgo: function (n) { return n + '時間前'; },
      daysAgo: function (n) { return n + '日前'; },
      monthsAgo: function (n) { return n + 'か月前'; },
      yearsAgo: function (n) { return n + '年前'; }
    },
    en: {
      loading: 'Loading from GitHub…',
      error: "Couldn't load from GitHub just now. Wait a bit and try reloading.",
      latest: function (rel, date) { return 'Last push: ' + rel + ' (' + date + ')'; },
      justNow: 'just now',
      minutesAgo: function (n) { return n + (n === 1 ? ' minute ago' : ' minutes ago'); },
      hoursAgo: function (n) { return n + (n === 1 ? ' hour ago' : ' hours ago'); },
      daysAgo: function (n) { return n + (n === 1 ? ' day ago' : ' days ago'); },
      monthsAgo: function (n) { return n + (n === 1 ? ' month ago' : ' months ago'); },
      yearsAgo: function (n) { return n + (n === 1 ? ' year ago' : ' years ago'); }
    }
  };
  function text() { return TEXT[lang()]; }

  function pad(n) { return String(n).padStart(2, '0'); }

  function relative(date) {
    var t = text();
    var sec = Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000));
    if (sec < 60) return t.justNow;
    var min = Math.floor(sec / 60);
    if (min < 60) return t.minutesAgo(min);
    var hour = Math.floor(min / 60);
    if (hour < 24) return t.hoursAgo(hour);
    var day = Math.floor(hour / 24);
    if (day < 30) return t.daysAgo(day);
    if (day < 365) return t.monthsAgo(Math.floor(day / 30));
    return t.yearsAgo(Math.floor(day / 365));
  }

  function fullDate(date) {
    var time = pad(date.getHours()) + ':' + pad(date.getMinutes());
    if (lang() === 'en') {
      return MONTHS[date.getMonth()] + ' ' + date.getDate() + ', ' +
        date.getFullYear() + ', ' + time;
    }
    return date.getFullYear() + '年' + (date.getMonth() + 1) + '月' +
      date.getDate() + '日 ' + time;
  }

  function shortDate(date) {
    return date.getFullYear() + '/' + pad(date.getMonth() + 1) + '/' +
      pad(date.getDate());
  }

  /* APIやキャッシュの中身は信用せず、使う形に整えてから表示する */
  function sanitize(list) {
    if (!Array.isArray(list)) return [];
    var out = [];
    list.forEach(function (item) {
      if (out.length >= 5 || !item || typeof item !== 'object') return;
      var sha = typeof item.sha === 'string' ? item.sha : '';
      var message = typeof item.message === 'string'
        ? item.message.split('\n')[0].trim() : '';
      var date = new Date(item.date);
      if (!/^[0-9a-f]{7,40}$/i.test(sha) || !message || isNaN(date.getTime())) return;
      var url = typeof item.url === 'string' &&
        item.url.indexOf('https://github.com/') === 0
        ? item.url
        : REPO_URL + '/commit/' + sha;
      out.push({ sha: sha, message: message, date: date.toISOString(), url: url });
    });
    return out;
  }

  function fromApi(data) {
    if (!Array.isArray(data)) return [];
    return sanitize(data.map(function (item) {
      var commit = (item && item.commit) || {};
      var committer = commit.committer || commit.author || {};
      return {
        sha: item && item.sha,
        message: commit.message,
        date: committer.date,
        url: item && item.html_url
      };
    }));
  }

  /* state: { kind: 'loading' | 'error' | 'ok', commits: [...] } */
  var state = { kind: 'loading', commits: [] };

  function render() {
    var t = text();
    body.textContent = '';
    host.setAttribute('aria-busy', state.kind === 'loading' ? 'true' : 'false');

    if (state.kind !== 'ok' || !state.commits.length) {
      var p = document.createElement('p');
      p.className = 'shr-github__status';
      p.textContent = state.kind === 'error' ? t.error : t.loading;
      body.appendChild(p);
      return;
    }

    var latestDate = new Date(state.commits[0].date);
    var latest = document.createElement('p');
    latest.className = 'shr-github__latest';
    latest.textContent = t.latest(relative(latestDate), fullDate(latestDate));
    body.appendChild(latest);

    var ul = document.createElement('ul');
    ul.className = 'shr-github__list';
    state.commits.forEach(function (c) {
      var date = new Date(c.date);
      var li = document.createElement('li');
      li.className = 'shr-github__row';

      var when = document.createElement('time');
      when.className = 'shr-github__date';
      when.dateTime = c.date;
      when.title = fullDate(date);
      when.textContent = shortDate(date);
      li.appendChild(when);

      var link = document.createElement('a');
      link.className = 'shr-github__message';
      link.href = c.url;
      link.target = '_blank';
      link.rel = 'noopener';
      link.textContent = c.message;
      li.appendChild(link);

      var sha = document.createElement('span');
      sha.className = 'shr-github__sha';
      sha.textContent = c.sha.slice(0, 7);
      li.appendChild(sha);

      ul.appendChild(li);
    });
    body.appendChild(ul);
  }

  function readCache() {
    try {
      var raw = localStorage.getItem(CACHE_KEY);
      if (!raw) return null;
      var parsed = JSON.parse(raw);
      var commits = sanitize(parsed && parsed.commits);
      if (!commits.length || typeof parsed.fetchedAt !== 'number') return null;
      return { fetchedAt: parsed.fetchedAt, commits: commits };
    } catch (e) {
      return null;
    }
  }

  function writeCache(commits) {
    try {
      localStorage.setItem(CACHE_KEY, JSON.stringify({
        fetchedAt: Date.now(),
        commits: commits
      }));
    } catch (e) { /* 保存できなくても表示は続ける */ }
  }

  var cache = readCache();
  if (cache) {
    state = { kind: 'ok', commits: cache.commits };
  }
  render();

  if (!cache || Date.now() - cache.fetchedAt >= CACHE_TTL_MS) {
    fetch(API_URL, { headers: { 'Accept': 'application/vnd.github+json' } })
      .then(function (r) {
        if (!r.ok) throw new Error('GitHub API ' + r.status);
        return r.json();
      })
      .then(function (data) {
        var commits = fromApi(data);
        if (!commits.length) throw new Error('GitHub API: no commits');
        state = { kind: 'ok', commits: commits };
        writeCache(commits);
        render();
      })
      .catch(function () {
        /* 古いキャッシュがあればそのまま出し、無ければ取得失敗を伝える */
        if (state.kind !== 'ok') {
          state = { kind: 'error', commits: [] };
          render();
        }
      });
  }

  /* 言語切替に追従する（切替UIのイベントと lang属性の変化の両方） */
  window.addEventListener('shr:langchange', render);
  if ('MutationObserver' in window) {
    new MutationObserver(render).observe(document.documentElement, {
      attributes: true,
      attributeFilter: ['lang']
    });
  }
})();
