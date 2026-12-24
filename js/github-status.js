/* しりとる GitHubのつぶつぶ（contribution graph）
   トップページに直近1年の contribution のマス目だけを描く。文字は出さない。
   - データは公開API（github-contributions-api.jogruber.de、トークン不要・CORS開放）
     から shiritoru-1 の直近1年分を取得する
   - localStorageに1時間キャッシュし、取得に失敗したら古いキャッシュ、
     それも無ければ空（level 0）のマス目だけを表示する
   - 受け取ったデータは検証・整形してから使う（HTMLとしては挿入しない） */
(function () {
  'use strict';

  var API_URL = 'https://github-contributions-api.jogruber.de/v4/shiritoru-1?y=last';
  var CACHE_KEY = 'shr-github-dots-v1';
  var CACHE_TTL_MS = 60 * 60 * 1000;
  var PLACEHOLDER_CELLS = 53 * 7;

  var host = document.querySelector('[data-shr-github]');
  if (!host) return;

  /* 旧コミット一覧のキャッシュはもう使わないので片付ける */
  try { localStorage.removeItem('shr-github-commits-v1'); } catch (e) {}

  function pad(n) { return String(n).padStart(2, '0'); }

  /* 'YYYY-MM-DD' をUTCの日付として厳密に検証する（2026-02-30 等は弾く） */
  function parseDate(str) {
    if (typeof str !== 'string') return null;
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(str);
    if (!m) return null;
    var y = Number(m[1]), mo = Number(m[2]), d = Number(m[3]);
    var date = new Date(Date.UTC(y, mo - 1, d));
    if (date.getUTCFullYear() !== y || date.getUTCMonth() !== mo - 1 ||
        date.getUTCDate() !== d) return null;
    return date;
  }

  function formatDate(date) {
    return date.getUTCFullYear() + '-' + pad(date.getUTCMonth() + 1) + '-' +
      pad(date.getUTCDate());
  }

  function clampInt(value, min, max) {
    var n = Math.round(Number(value));
    if (!isFinite(n)) return min;
    return Math.min(max, Math.max(min, n));
  }

  /* APIやキャッシュの中身は信用せず、日付順に並べ直し、
     抜けている日は level 0 で埋めて曜日の位置をずらさない */
  function sanitize(list) {
    if (!Array.isArray(list)) return [];
    var byDate = {};
    list.forEach(function (item) {
      if (!item || typeof item !== 'object') return;
      var date = parseDate(item.date);
      if (!date) return;
      byDate[formatDate(date)] = {
        date: formatDate(date),
        count: clampInt(item.count, 0, 9999),
        level: clampInt(item.level, 0, 4)
      };
    });
    var dates = Object.keys(byDate).sort();
    if (!dates.length) return [];
    var out = [];
    var cursor = parseDate(dates[0]);
    var last = parseDate(dates[dates.length - 1]);
    while (cursor <= last && out.length < 400) {
      var key = formatDate(cursor);
      out.push(byDate[key] || { date: key, count: 0, level: 0 });
      cursor = new Date(cursor.getTime() + 24 * 60 * 60 * 1000);
    }
    return out;
  }

  function cell(level, title) {
    var span = document.createElement('span');
    span.className = 'shr-github-dots__cell';
    span.setAttribute('data-level', String(level));
    if (title) span.title = title;
    return span;
  }

  /* days が空なら空のマス目だけ（読み込み前・取得失敗時） */
  function render(days) {
    var frag = document.createDocumentFragment();
    if (!days.length) {
      for (var i = 0; i < PLACEHOLDER_CELLS; i++) frag.appendChild(cell(0));
    } else {
      /* 先頭の曜日ぶん空けて、日曜始まりの列に合わせる */
      var blanks = parseDate(days[0].date).getUTCDay();
      for (var b = 0; b < blanks; b++) {
        var blank = document.createElement('span');
        blank.className = 'shr-github-dots__cell shr-github-dots__cell--blank';
        frag.appendChild(blank);
      }
      days.forEach(function (day) {
        frag.appendChild(cell(day.level,
          day.date + ': ' + day.count +
            (day.count === 1 ? ' contribution' : ' contributions')));
      });
    }
    host.textContent = '';
    host.appendChild(frag);
  }

  function readCache() {
    try {
      var raw = localStorage.getItem(CACHE_KEY);
      if (!raw) return null;
      var parsed = JSON.parse(raw);
      var days = sanitize(parsed && parsed.days);
      if (!days.length || typeof parsed.fetchedAt !== 'number') return null;
      return { fetchedAt: parsed.fetchedAt, days: days };
    } catch (e) {
      return null;
    }
  }

  function writeCache(days) {
    try {
      localStorage.setItem(CACHE_KEY, JSON.stringify({
        fetchedAt: Date.now(),
        days: days
      }));
    } catch (e) { /* 保存できなくても表示は続ける */ }
  }

  var cache = readCache();
  render(cache ? cache.days : []);

  if (!cache || Date.now() - cache.fetchedAt >= CACHE_TTL_MS) {
    host.setAttribute('aria-busy', 'true');
    fetch(API_URL)
      .then(function (r) {
        if (!r.ok) throw new Error('contributions API ' + r.status);
        return r.json();
      })
      .then(function (data) {
        var days = sanitize(data && data.contributions);
        if (!days.length) throw new Error('contributions API: no data');
        writeCache(days);
        render(days);
      })
      .catch(function () {
        /* 古いキャッシュか空のマス目のまま。エラーの文字は出さない */
      })
      .then(function () {
        host.setAttribute('aria-busy', 'false');
      });
  } else {
    host.setAttribute('aria-busy', 'false');
  }
})();
