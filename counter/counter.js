/* しりとる アクセスカウンター
   <div class="shr-counter" data-shr-counter data-page="home">…</div>
   を置いてこのJSを読み込むだけ。他ページでは data-page を変える。 */
(function () {
  'use strict';
  var script = document.currentScript;
  var base = script ? script.src.replace(/counter\.js.*$/, '') : './counter/';

  function pad(n) { return String(n).padStart(6, '0'); }

  /* 日英切替（js/site-controls.js が cookie/localStorage とイベントで知らせる） */
  function lang() {
    try {
      var m = document.cookie.match(/(?:^|; )shr-lang=([^;]*)/);
      var v = m ? decodeURIComponent(m[1]) : localStorage.getItem('shr-lang');
      return v === 'en' ? 'en' : 'ja';
    } catch (e) { return 'ja'; }
  }
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
                'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var TEXT = {
    ja: {
      digitsLabel: function (total) { return total + '番目'; },
      barLabel: function (next) { return '←' + next + 'アクセスまでの達成率'; },
      milestoneCount: function (count) { return count + 'アクセス'; },
      milestoneDate: function (y, m, d) { return y + '年' + m + '月' + d + '日'; },
      milestoneUnknown: '2026年??月??日',
      kiriban: '(+_+)おめでとう！キリ番踏んだね！',
      error: 'カウンターの読み込みに失敗しました。少し待って再読み込みしてみてください。'
    },
    en: {
      digitsLabel: function (total) { return 'No. ' + total; },
      barLabel: function (next) {
        return '← progress to ' + Number(next).toLocaleString('en-US') + ' visits';
      },
      milestoneCount: function (count) {
        return Number(count).toLocaleString('en-US') + ' visits';
      },
      milestoneDate: function (y, m, d) {
        return MONTHS[Number(m) - 1] + ' ' + Number(d) + ', ' + y;
      },
      milestoneUnknown: '2026-??-??',
      kiriban: '(+_+) Congrats — you hit the kiriban!',
      error: 'The counter failed to load. Wait a bit and try reloading.'
    }
  };
  function text() { return TEXT[lang()]; }

  function renderDigits(el, total) {
    var box = el.querySelector('.shr-counter__digits');
    if (!box) return;
    box.setAttribute('aria-label', text().digitsLabel(total));
    var target = pad(total).split('');
    box.innerHTML = '';
    target.forEach(function (d, i) {
      var s = document.createElement('span');
      s.className = 'shr-counter__digit';
      s.textContent = d;
      box.appendChild(s);
    });
  }

  function renderMilestones(list) {
    // 「ここまでの道のり」を自動記録で置き換える（取得できなければHTMLのまま）
    var table = document.querySelector('.access-history .table');
    if (!table || !list || !list.length) return;
    table.innerHTML = '';
    list.forEach(function (m) {
      var c = document.createElement('p');
      c.className = 'count';
      c.textContent = text().milestoneCount(m.count);
      var d = document.createElement('p');
      d.className = 'date';
      if (m.date) {
        var p = m.date.split('-');
        d.textContent = text().milestoneDate(p[0], p[1], p[2]);
      } else {
        d.textContent = text().milestoneUnknown;
      }
      table.appendChild(c);
      table.appendChild(d);
    });
  }

  function renderKiriban(el, data) {
    // キリ番は100ごとだけ（999や1111などのゾロ目は対象外）。
    // 実際に踏んだ人（今回カウントされた人）にだけ祝いを出す。
    // total がキリ番のまま再読み込みした人や、30秒以内の再訪では出さない。
    if (!data.counted || !data.total || data.total % 100 !== 0) return;
    var scope = el.parentElement || document;
    var existing = scope.querySelector('.shr-counter__kiriban');
    if (existing) { existing.textContent = text().kiriban; return; }
    var p = document.createElement('p');
    p.className = 'shr-counter__kiriban';
    p.setAttribute('role', 'status');
    // BBSの点滅行の下に、小さく薄い文字でひっそり出す
    p.style.cssText = 'margin:4px 0 0;font-size:12px;line-height:1.6;color:#6e6e73;letter-spacing:0.02em;text-align:left;';
    p.textContent = text().kiriban;
    var bbs = scope.querySelector('.shr-counter-bbs');
    if (bbs && bbs.parentNode) {
      bbs.parentNode.insertBefore(p, bbs.nextSibling);
    } else {
      el.appendChild(p);
    }
  }

  function render(el, data) {
    renderDigits(el, data.total);
    var bar = el.querySelector('.shr-counter__bar i');
    if (bar) {
      var pct = Math.max(0, Math.min(100, data.total / data.next_milestone * 100));
      var label = el.querySelector('[data-shr-bar-label]');
      if (label) label.textContent = text().barLabel(data.next_milestone);
      requestAnimationFrame(function () { bar.style.width = pct + '%'; });
    }
    renderMilestones(data.milestones);
    renderKiriban(el, data);
    el.removeAttribute('aria-busy');
  }

  document.querySelectorAll('[data-shr-counter]').forEach(function (el) {
    var page = el.getAttribute('data-page') || 'home';
    var lastData = null;
    var failed = false;
    window.addEventListener('shr:langchange', function () {
      if (lastData) render(el, lastData);
      else if (failed) {
        var main = el.querySelector('.shr-counter__main');
        if (main) main.textContent = text().error;
      }
    });
    fetch(base + 'counter.php?page=' + encodeURIComponent(page), {
      method: 'POST',
      credentials: 'same-origin'
    })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (data) {
        lastData = data;
        render(el, data);
      })
      .catch(function () {
        failed = true;
        var main = el.querySelector('.shr-counter__main');
        if (main) main.textContent = text().error;
      });
  });
})();
