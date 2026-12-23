/* しりとる アクセスカウンター
   <div class="shr-counter" data-shr-counter data-page="home">…</div>
   を置いてこのJSを読み込むだけ。他ページでは data-page を変える。 */
(function () {
  'use strict';
  var script = document.currentScript;
  var base = script ? script.src.replace(/counter\.js.*$/, '') : './counter/';

  function pad(n) { return String(n).padStart(6, '0'); }

  function renderDigits(el, total) {
    var box = el.querySelector('.shr-counter__digits');
    if (!box) return;
    box.setAttribute('aria-label', total + '番目');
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
      c.textContent = m.count + 'アクセス';
      var d = document.createElement('p');
      d.className = 'date';
      if (m.date) {
        var p = m.date.split('-');
        d.textContent = p[0] + '年' + p[1] + '月' + p[2] + '日';
      } else {
        d.textContent = '2026年??月??日';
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
    if (scope.querySelector('.shr-counter__kiriban')) return;
    var p = document.createElement('p');
    p.className = 'shr-counter__kiriban';
    p.setAttribute('role', 'status');
    // BBSの点滅行の下に、小さく薄い文字でひっそり出す
    p.style.cssText = 'margin:4px 0 0;font-size:12px;line-height:1.6;color:#6e6e73;letter-spacing:0.02em;text-align:left;';
    p.textContent = '(+_+)おめでとう！キリ番踏んだね！';
    var bbs = scope.querySelector('.shr-counter-bbs');
    if (bbs && bbs.parentNode) {
      bbs.parentNode.insertBefore(p, bbs.nextSibling);
    } else {
      el.appendChild(p);
    }
  }

  document.querySelectorAll('[data-shr-counter]').forEach(function (el) {
    var page = el.getAttribute('data-page') || 'home';
    fetch(base + 'counter.php?page=' + encodeURIComponent(page), {
      method: 'POST',
      credentials: 'same-origin'
    })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (data) {
        renderDigits(el, data.total);
        var bar = el.querySelector('.shr-counter__bar i');
        if (bar) {
          var pct = Math.max(0, Math.min(100, data.total / data.next_milestone * 100));
          var label = el.querySelector('[data-shr-bar-label]');
          if (label) label.textContent = '←' + data.next_milestone + 'アクセスまでの達成率';
          requestAnimationFrame(function () { bar.style.width = pct + '%'; });
        }
        renderMilestones(data.milestones);
        renderKiriban(el, data);
        el.removeAttribute('aria-busy');
      })
      .catch(function () {
        var main = el.querySelector('.shr-counter__main');
        if (main) main.textContent = 'カウンターの読み込みに失敗しました。少し待って再読み込みしてみてください。';
      });
  });
})();
