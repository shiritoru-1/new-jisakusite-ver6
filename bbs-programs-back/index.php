<?php
require __DIR__ . '/lib.php';
bbs_session_start();
require __DIR__ . '/push.php';

function flash(string $type, string $msg): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

// 日付が変わるとIDも変わる（IPアドレスは保存せず、ハッシュの一部だけ使う）
function make_author_id(): string
{
    $key = cfg('id_secret') . date('Y-m-d');
    return substr(hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''), $key), 0, 8);
}

// 設定が未定義でも警告を出さずに読む
function opt(string $key, $default = null)
{
    try {
        $v = @cfg($key);
    } catch (Throwable $e) {
        return $default;
    }
    return ($v === null || $v === '') ? $default : $v;
}

// ----- 書き込み処理 -----
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $now = time();
    // bot・偽造投稿対策: CSRFトークン、honeypot、表示直後の投稿拒否
    $tokenOk = !empty($_SESSION['post_csrf'])
        && hash_equals($_SESSION['post_csrf'], (string)($_POST['csrf'] ?? ''));
    $honeypotOk = trim((string)($_POST['website'] ?? '')) === '';
    $tooFast = $now - (int)($_SESSION['form_shown_at'] ?? 0) < 2;
    if (!$tokenOk || !$honeypotOk || $tooFast) {
        flash('err', '投稿を受け付けられませんでした。ページを再読み込みして、少し待ってから書き込んでください');
        header('Location: index.php#form');
        exit;
    }
    $wait = cfg('post_interval_sec') - ($now - ($_SESSION['last_post'] ?? 0));
    if ($wait <= 0) {
        $wait = ip_throttle();   // Cookieを使わない連投も止める
    }
    if ($wait > 0) {
        flash('err', "連続投稿の制限中です。あと{$wait}秒待ってから書き込んでください");
    } else {
        try {
            add_post(
                (string)($_POST['name'] ?? ''),
                (string)($_POST['body'] ?? ''),
                $_FILES['image'] ?? null,
                false,
                make_author_id()
            );
            push_notify_later((string)($_POST['push_ep'] ?? ''));
            $_SESSION['last_post'] = $now;
            flash('ok', '書き込みました');
        } catch (BbsException $e) {
            flash('err', $e->getMessage());
        }
    }
    header('Location: index.php#form');
    exit;
}

if (empty($_SESSION['post_csrf'])) {
    $_SESSION['post_csrf'] = bin2hex(random_bytes(16));
}
$_SESSION['form_shown_at'] = time();

// ----- 表示データ（新しい投稿を上に） -----
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$posts = load_posts();
$total = count($posts);
$perPage = cfg('posts_per_page');
$showAll = isset($_GET['all']);
$visible = ($showAll || $total <= $perPage) ? $total : $perPage;
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script>/* 表示前に保存済みの言語・テーマを当てる（初期値は日本語・ホワイト）。保存先はcookieとlocalStorageの両方で、どちらかに残っていれば拾う */(function(){function c(k){var m=document.cookie.match(new RegExp('(?:^|; )'+k+'=([^;]*)'));return m?decodeURIComponent(m[1]):null}function g(k){try{return c(k)||localStorage.getItem(k)}catch(e){try{return c(k)}catch(e2){return null}}}var t=g('shr-theme'),l=g('shr-lang');document.documentElement.setAttribute('data-theme',t==='dark'?'dark':'light');document.documentElement.lang=l==='en'?'en':'ja';})();</script>
<title>BBS</title>
<style>
:root{--bg:#fff;--surface:#fff;--ink:#1d1d1f;--sub:#6e6e73;--line:#e8e8ed;--field:#d2d2d7;--soft:#f5f5f7;--placeholder:#8e8e93;--accent:#4a76a8;--accent-bg:#4a76a8;--accent-bg-hover:#3d648f;--err-ink:#a3403a;--err-bg:#fbf2f1;--shadow:rgba(0,0,0,.1);color-scheme:light}
html[data-theme="dark"]{--bg:#101012;--surface:#1c1c1e;--ink:#f5f5f7;--sub:#a1a1a6;--line:#2c2c2e;--field:#3a3a3c;--soft:#1c1c1e;--accent:#8ab4f8;--accent-bg-hover:#5b87bb;--err-ink:#ff8a80;--err-bg:#3a1c1a;--shadow:rgba(0,0,0,.5);color-scheme:dark}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"SF Pro Display","Hiragino Sans","Noto Sans JP",sans-serif;font-size:15px;font-weight:300;line-height:1.85;-webkit-font-smoothing:antialiased;-webkit-text-size-adjust:100%}
.wrap{max-width:680px;margin:0 auto;padding:48px 24px 120px}
a{color:inherit;text-underline-offset:3px}
:focus-visible{outline:2px solid var(--accent);outline-offset:2px}

.midashi{margin-bottom:40px}
#notifyBtn{margin-top:12px;padding:6px 16px;border:1px solid var(--field);border-radius:999px;background:var(--surface);color:var(--ink);font:inherit;font-size:12px;cursor:pointer}
.welcome{margin:16px 0 0;font-size:14px;line-height:1.8;color:var(--ink);opacity:.8}
.midashi h1{margin:20px 0 0;font-size:40px;font-weight:300;letter-spacing:-.01em;line-height:1.2}

.flash{margin:0 0 24px;padding:12px 16px;border-radius:8px;background:var(--soft);font-size:13px;font-weight:400}
.flash.err{color:var(--err-ink);background:var(--err-bg)}

.composer{display:grid;gap:12px;padding-bottom:40px;border-bottom:1px solid var(--field)}
.composer.drag{background:var(--soft);outline:1px dashed var(--accent);outline-offset:8px}
.composer input[type=text],.composer textarea{width:100%;padding:12px 14px;border:1px solid var(--field);border-radius:8px;background:var(--surface);color:inherit;font:inherit;font-size:16px}
.composer input[type=text]:focus,.composer textarea:focus{outline:0;border-color:var(--accent);box-shadow:0 0 0 3px rgba(74,118,168,.18)}
.composer ::placeholder{color:var(--placeholder)}
.composer textarea{min-height:128px;resize:vertical}
.row{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px 16px}
.row input{max-width:100%;color:var(--sub);font:inherit;font-size:12px}
.row input::file-selector-button{margin-right:12px;padding:5px 14px;border:1px solid var(--field);border-radius:999px;background:var(--surface);color:var(--ink);font:inherit;cursor:pointer}
#count{color:var(--sub);font-size:12px;font-variant-numeric:tabular-nums}
.send{margin-left:auto;padding:9px 32px;border:0;border-radius:999px;background:var(--accent-bg);color:#fff;font:inherit;font-size:14px;font-weight:400;letter-spacing:.06em;cursor:pointer}
.send:hover{background:var(--accent-bg-hover)}
.send:disabled{opacity:.5;cursor:default}
.preview{justify-self:start;max-height:120px;max-width:100%;border-radius:8px}
.preview[hidden]{display:none}

.post{padding:28px 0;border-bottom:1px solid var(--line);scroll-margin-top:12px}
.post:target{background:var(--soft);box-shadow:0 0 0 100vmax var(--soft);clip-path:inset(0 -100vmax)}
.post-head{display:flex;flex-wrap:wrap;align-items:baseline;gap:0 12px;color:var(--sub);font-size:12px;font-weight:400;font-variant-numeric:tabular-nums}
.no{color:var(--accent);font-weight:500;text-decoration:none}
.name{color:var(--ink);font-size:13px;font-weight:500;overflow-wrap:anywhere}
.admin{color:var(--accent);font-weight:500}
.reply-btn{margin-left:auto;padding:2px 8px;border:0;background:none;color:var(--sub);font:inherit;cursor:pointer}
.reply-btn:hover{color:var(--accent)}
.body{margin-top:10px;overflow-wrap:anywhere}
.body a{color:var(--accent)}
.post img{display:block;max-width:100%;max-height:280px;margin-top:16px;border-radius:8px}
.removed{margin-top:12px;color:var(--sub);font-size:12px}
.peek{position:absolute;z-index:20;width:min(360px,90vw);max-height:240px;overflow:hidden;padding:14px 18px;background:var(--surface);border:1px solid var(--field);border-radius:12px;box-shadow:0 8px 32px var(--shadow);pointer-events:none}
.peek img{max-width:100%;max-height:90px}
.more{margin-top:40px;text-align:center;color:var(--accent);font-size:13px;font-weight:400}
.empty{padding:80px 0;text-align:center;color:var(--sub)}

@media (max-width:480px){
  .wrap{padding:24px 18px 80px}
  .midashi{margin-bottom:28px}
  .midashi h1{font-size:32px}
}
</style>
<link rel="manifest" href="manifest.json">
</head>
<body id="top">
<div class="wrap">
  <header class="midashi">
    <h1>BBS</h1>
    <p class="welcome">ようこそBBS(掲示板)へ！<br>キリ番踏んだりしたらここに書き込んでね～<br>それとまじでなんでもないことでいいんで書き込んでいってください。中の人が喜びます！<br>本当によろしくです。「ども」とかだけでもいいんで！！</p>
    <button type="button" id="notifyBtn" hidden>通知をオンにする</button>
  </header>

  <?php if ($flash): ?>
    <p class="flash <?= $flash['type'] === 'ok' ? 'ok' : 'err' ?>"><?= h($flash['msg']) ?></p>
  <?php endif; ?>

  <form class="composer" id="form" method="post" action="index.php" enctype="multipart/form-data">
    <input type="hidden" name="push_ep">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['post_csrf']) ?>">
    <span aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden"><input type="text" name="website" tabindex="-1" autocomplete="off"></span>
    <input type="text" name="name" maxlength="20" placeholder="名無しさん" aria-label="名前">
    <textarea name="body" required maxlength="1000" placeholder="本文" aria-label="本文"></textarea>
    <img class="preview" id="preview" alt="添付画像のプレビュー" hidden>
    <div class="row">
      <input type="file" name="image" accept="image/jpeg,image/png,image/gif" aria-label="画像（任意・1枚まで）">
      <span id="count"></span>
    </div>
    <div class="row">
      <button type="submit" class="send" id="sendBtn">書き込む</button>
    </div>
  </form>

  <main>
    <?php if ($total === 0): ?><div class="empty">まだ書き込みはありません。</div><?php endif; ?>

    <?php for ($i = $total - 1; $i >= $total - $visible; $i--): $p = $posts[$i]; ?>
      <article class="post" id="p<?= (int)$p['no'] ?>">
        <div class="post-main">
          <div class="post-head">
            <a class="no" href="#p<?= (int)$p['no'] ?>"><?= (int)$p['no'] ?></a>
            <span class="name"><?= h($p['name']) ?></span>
            <?php if (!empty($p['is_admin'])): ?>
              <span class="admin">管理者</span>
            <?php elseif (!empty($p['author_id'])): ?>
              <span>ID:<?= h($p['author_id']) ?></span>
            <?php endif; ?>
            <span><?= h($p['created']) ?></span>
          </div>

          <div class="body"><?= render_body($p['body']) ?></div>

          <?php if (!empty($p['image'])): ?>
            <a href="uploads/<?= h($p['image']) ?>" target="_blank" rel="noopener">
              <img src="uploads/<?= h($p['image']) ?>" alt="投稿画像" loading="lazy">
            </a>
          <?php elseif (!empty($p['image_removed'])): ?>
            <div class="removed">※容量管理のため画像を削除しました</div>
          <?php endif; ?>
        </div>
      </article>
    <?php endfor; ?>

    <?php if ($visible < $total): ?>
      <p class="more"><a href="index.php?all=1">過去の書き込みも表示</a></p>
    <?php elseif ($showAll && $total > $perPage): ?>
      <p class="more"><a href="index.php">最新の書き込みだけ表示</a></p>
    <?php endif; ?>
  </main>
</div>

<script>
(function () {
  var $ = function (id) { return document.getElementById(id); };
  var form = $('form'), btn = $('sendBtn');
  var name = form.elements.name, body = form.elements.body, file = form.elements.image;
  var preview = $('preview');
  var posts = [].slice.call(document.querySelectorAll('.post'));
  function load(k) { try { return localStorage.getItem(k) || ''; } catch (e) { return ''; } }
  function save(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

  // 名前と下書きを保存（投稿に成功したら下書きは消す）
  if (document.querySelector('.flash.ok')) save('bbs_draft', '');
  name.value = load('bbs_name');
  body.value = load('bbs_draft');
  function count() { $('count').textContent = body.value.length + ' / 1000'; }
  name.addEventListener('input', function () { save('bbs_name', name.value); });
  body.addEventListener('input', function () { save('bbs_draft', body.value); count(); });
  count();

  // 画像：プレビュー、ドラッグ＆ドロップ、貼り付け
  function show() {
    var f = file.files[0];
    preview.hidden = !f;
    if (f) preview.src = URL.createObjectURL(f);
  }
  function take(files, e) {
    if (!files || !files[0] || !/^image\/(jpeg|png|gif)$/.test(files[0].type)) return;
    e.preventDefault();
    var dt = new DataTransfer();
    dt.items.add(files[0]);
    file.files = dt.files;
    show();
  }
  file.addEventListener('change', show);
  body.addEventListener('paste', function (e) { take(e.clipboardData.files, e); });
  form.addEventListener('dragover', function (e) { e.preventDefault(); form.classList.add('drag'); });
  form.addEventListener('dragleave', function () { form.classList.remove('drag'); });
  form.addEventListener('drop', function (e) { e.preventDefault(); form.classList.remove('drag'); take(e.dataTransfer.files, e); });

  // 返信ボタン
  posts.forEach(function (p) {
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'reply-btn'; b.textContent = '返信';
    b.onclick = function () {
      body.value += (body.value && !/\n$/.test(body.value) ? '\n' : '') + '>>' + p.id.slice(1) + '\n';
      save('bbs_draft', body.value); count();
      form.scrollIntoView({ block: 'nearest' });
      body.focus();
    };
    p.querySelector('.post-head').appendChild(b);
  });

  // >>番号 に触れると元の書き込みを表示
  var peek;
  function hide() { if (peek) { peek.remove(); peek = null; } }
  document.querySelectorAll('.body a').forEach(function (a) {
    var m = a.textContent.match(/^(?:>>|＞＞)(\d+)$/);
    var t = m && $('p' + Number(m[1]));
    if (!t) return;
    a.addEventListener('mouseenter', function () {
      hide();
      peek = t.querySelector('.post-main').cloneNode(true);
      peek.className = 'peek';
      peek.querySelector('.reply-btn').remove();
      var r = a.getBoundingClientRect();
      peek.style.top = (r.bottom + scrollY + 8) + 'px';
      peek.style.left = Math.max(8, Math.min(r.left, innerWidth - 370)) + 'px';
      document.body.appendChild(peek);
    });
    a.addEventListener('mouseleave', hide);
  });

  // 二重送信防止、Ctrl(⌘)+Enterで送信
  function reset() { form.dataset.sending = ''; btn.disabled = false; btn.textContent = '書き込む'; }
  window.addEventListener('pageshow', reset);
  body.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && !e.isComposing && !btn.disabled) form.requestSubmit();
  });
  form.addEventListener('submit', function (e) {
    if (form.dataset.sending === '1') { e.preventDefault(); return; }
    form.dataset.sending = '1'; btn.disabled = true; btn.textContent = '送信中…';
    setTimeout(reset, 10000);
  });
})();
</script>
<script>
(function () {
  var btn = document.getElementById('notifyBtn');
  var ep = document.getElementById('form').elements.push_ep;
  if (!('serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window)) return;
  var inFrame = window.top !== window;
  function show(sub) {
    ep.value = sub ? sub.endpoint : '';
    btn.textContent = sub ? '通知をオフにする' : (inFrame ? '通知設定（別タブで開く）' : '通知をオンにする');
    btn.hidden = false;
  }
  function send(sub, remove) {
    return fetch('push.php', { method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ endpoint: sub.endpoint, remove: remove }) })
      .then(function (r) { if (!r.ok) throw new Error(r.status); });
  }
  function bytes(s) {
    var b = atob(s.replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(b, function (c) { return c.charCodeAt(0); });
  }
  navigator.serviceWorker.register('sw.js');
  navigator.serviceWorker.ready.then(function (reg) {
    reg.pushManager.getSubscription().then(show);
    btn.onclick = function () {
      // iframe内では許可ダイアログが出ない端末が多いので、単独ページで設定してもらう
      if (inFrame && !ep.value) { window.open(location.pathname, '_blank'); return; }
      // 許可の確認はクリック直後に出す
      var permission = Notification.requestPermission();
      btn.disabled = true;
      reg.pushManager.getSubscription().then(function (sub) {
        if (sub) {
          return send(sub, true).then(function () { return sub.unsubscribe(); }).then(function () { show(null); });
        }
        return permission.then(function (p) {
          if (p !== 'granted') { alert('ブラウザの設定で通知を許可してください'); return; }
          return fetch('push.php?key').then(function (r) { return r.json(); })
            .then(function (k) { return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes(k.key) }); })
            .then(function (s) { return send(s, false).then(function () { show(s); }); });
        });
      }).catch(function () { alert('通知の設定に失敗しました'); })
        .then(function () { btn.disabled = false; });
    };
  });
})();
</script>
<!-- 日英・ホワイト/ダーク追従（親ページでの切替にも追従する） -->
<script src="bbs-theme.js?v=20261223h"></script>
</body>
</html>