<?php
require __DIR__ . '/lib.php';
bbs_session_start();
require __DIR__ . '/push.php';

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

// ----- ログイン -----
// ----- ログインの総当たり対策 -----
// IPごとに15分間で5回まで、サイト全体では15分間で50回まで。超えたら、正しいパスワードでも一時的に受け付けない
const LOGIN_MAX_PER_IP = 5;
const LOGIN_MAX_TOTAL = 50;
const LOGIN_WINDOW = 900;

// 'try'  : 試行を記録して、制限中なら待つ秒数を返す（0なら試行してよい）
// 'ok'   : ログイン成功。このIPの記録を消す
function login_guard(string $mode): int
{
    $key = substr(hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''), cfg('id_secret') . 'login'), 0, 16);
    $file = BBS_DATA_DIR . '/login_fail.php';
    return with_lock(function () use ($mode, $key, $file) {
        $now = time();
        $d = ['ip' => [], 'all' => []];
        if (is_file($file)) {
            $s = (string)file_get_contents($file);
            $d = json_decode((string)substr($s, strpos($s, "\n") + 1), true) ?: $d;
        }
        $recent = fn (array $t) => array_values(array_filter($t, fn ($x) => $x > $now - LOGIN_WINDOW));
        $d['all'] = $recent($d['all'] ?? []);
        foreach ($d['ip'] ?? [] as $k => $t) {
            $d['ip'][$k] = $recent($t);
            if (!$d['ip'][$k]) unset($d['ip'][$k]);
        }
        $mine = $d['ip'][$key] ?? [];
        $wait = 0;
        if ($mode === 'ok') {
            unset($d['ip'][$key]);
            array_pop($d['all']);
        } else {
            if (count($mine) >= LOGIN_MAX_PER_IP) $wait = max($wait, $mine[0] + LOGIN_WINDOW - $now);
            if (count($d['all']) >= LOGIN_MAX_TOTAL) $wait = max($wait, $d['all'][0] + LOGIN_WINDOW - $now);
            if ($wait <= 0) {   // 成功するまでは失敗として数える（同時に何回も試されても数え漏れない）
                $d['ip'][$key] = array_merge($mine, [$now]);
                $d['all'][] = $now;
            }
        }
        ensure_dirs();
        file_put_contents($file, "<?php exit; ?>\n" . json_encode($d), LOCK_EX);
        return max(0, $wait);
    });
}

$loginError = '';
if (isset($_POST['login'])) {
    $wait = login_guard('try');
    if ($wait > 0) {
        $loginError = 'ログインの失敗が続いたため、約' . (int)ceil($wait / 60) . '分後にもう一度お試しください';
    } elseif (password_verify((string)($_POST['password'] ?? ''), cfg('admin_password_hash'))) {
        login_guard('ok');
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        header('Location: admin.php');
        exit;
    } else {
        sleep(1);
        $loginError = 'パスワードが違います';
    }
}

if (empty($_SESSION['admin'])) {
    ?>
    <!DOCTYPE html>
    <html lang="ja">
    <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
<script>/* 表示前に保存済みの言語・テーマを当てる（初期値は日本語・ホワイト）。保存先はcookieとlocalStorageの両方で、どちらかに残っていれば拾う */(function(){function c(k){var m=document.cookie.match(new RegExp('(?:^|; )'+k+'=([^;]*)'));return m?decodeURIComponent(m[1]):null}function g(k){try{return c(k)||localStorage.getItem(k)}catch(e){try{return c(k)}catch(e2){return null}}}var t=g('shr-theme'),l=g('shr-lang');document.documentElement.setAttribute('data-theme',t==='dark'?'dark':'light');document.documentElement.lang=l==='en'?'en':'ja';})();</script>
    <meta name="robots" content="noindex">
    <title>BBS 管理</title>
    <style>
      :root { --ink:#1d1d1f; --bg:#f2f2f7; --card:#fff; --field:#f2f2f7; --err:#b3261e; color-scheme:light; }
      html[data-theme="dark"] { --ink:#f5f5f7; --bg:#101012; --card:#1c1c1e; --field:#2c2c2e; --err:#ff8a80; color-scheme:dark; }
      body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center;
             background:var(--bg); font-family: system-ui, "Hiragino Sans", "Yu Gothic", sans-serif; color:var(--ink); }
      .card { background:var(--card); border-radius:22px; padding:28px 24px; width:min(320px, 90vw); box-shadow:0 10px 30px rgba(0,0,0,.08); }
      h1 { font-size:18px; margin:0 0 14px; }
      input { width:100%; box-sizing:border-box; padding:12px 14px; border:0; border-radius:14px; background:var(--field); color:var(--ink); font:inherit; margin-bottom:10px; }
      button { width:100%; background:var(--ink); color:var(--bg); border:0; border-radius:999px; padding:12px; font:inherit; font-weight:600; cursor:pointer; }
      .err { color:var(--err); font-size:13px; margin:0 0 10px; }
    </style>
    </head>
    <body>
      <form class="card" method="post" action="admin.php">
        <h1>BBS 管理画面</h1>
        <?php if ($loginError !== ''): ?><p class="err"><?= h($loginError) ?></p><?php endif; ?>
        <input type="password" name="password" placeholder="管理用パスワード" aria-label="管理用パスワード" required autofocus autocomplete="current-password">
        <button type="submit" name="login" value="1">ログイン</button>
      </form>
    <!-- 日英・ホワイト/ダーク追従 -->
<script src="bbs-theme.js?v=20261223h"></script>
</body>
    </html>
    <?php
    exit;
}

// ----- 管理操作 -----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        exit(($_COOKIE['shr-lang'] ?? '') === 'en' ? 'Invalid request.' : '不正なリクエストです');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'post') {
        try {
            add_post((string)($_POST['name'] ?? ''), (string)($_POST['body'] ?? ''), $_FILES['image'] ?? null, true, null);
            push_notify_later();
            $_SESSION['notice'] = '管理者として書き込みました';
        } catch (BbsException $e) {
            $_SESSION['notice'] = $e->getMessage();
        }
    } elseif ($action === 'delete') {
        $ok = delete_post_by_id((string)($_POST['id'] ?? ''));
        $_SESSION['notice'] = $ok ? '投稿を削除しました' : '投稿が見つかりませんでした';
    } elseif ($action === 'delete_many') {
        $ids = array_slice(array_unique(array_map('strval', (array)($_POST['ids'] ?? []))), 0, 200);
        $n = 0;
        foreach ($ids as $id) {
            if (delete_post_by_id($id)) $n++;
        }
        $_SESSION['notice'] = "{$n}件の投稿を削除しました";
    } elseif ($action === 'prune') {
        $n = with_lock(function () {
            $posts = load_posts();
            $n = prune_old_images($posts);
            save_posts($posts);
            return $n;
        });
        $_SESSION['notice'] = "容量チェックを実行しました（削除した画像: {$n}件）";
    } elseif ($action === 'test_push') {
        push_notify_all();
        $_SESSION['notice'] = 'テスト通知を送信しました';
    }

    header('Location: admin.php');
    exit;
}

// ----- 表示 -----
$notice = $_SESSION['notice'] ?? '';
unset($_SESSION['notice']);

$posts = load_posts();
$imageCount = count(array_filter($posts, fn ($p) => !empty($p['image'])));
$usage = image_storage_bytes($posts);
$limit = cfg('storage_limit_bytes');
$pct = $limit > 0 ? min(100, (int)round($usage / $limit * 100)) : 0;
$subCount = count(push_read('subs'));
$csrf = $_SESSION['csrf'];
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script>/* 表示前に保存済みの言語・テーマを当てる（初期値は日本語・ホワイト）。保存先はcookieとlocalStorageの両方で、どちらかに残っていれば拾う */(function(){function c(k){var m=document.cookie.match(new RegExp('(?:^|; )'+k+'=([^;]*)'));return m?decodeURIComponent(m[1]):null}function g(k){try{return c(k)||localStorage.getItem(k)}catch(e){try{return c(k)}catch(e2){return null}}}var t=g('shr-theme'),l=g('shr-lang');document.documentElement.setAttribute('data-theme',t==='dark'?'dark':'light');document.documentElement.lang=l==='en'?'en':'ja';})();</script>
<meta name="robots" content="noindex">
<title>BBS 管理</title>
<style>
:root { --ink:#1d1d1f; --sub:#8e8e93; --bg:#f2f2f7; --card:#fff; --line:rgba(0,0,0,.07); --navy:rgb(17,21,54); --danger-bg:#fdecea; --danger:#b3261e; --ok:#34c759; --warn:#ff9f0a; color-scheme:light; }
html[data-theme="dark"] { --ink:#f5f5f7; --sub:#98989d; --bg:#101012; --card:#1c1c1e; --line:rgba(255,255,255,.1); --navy:#5e6ad2; --danger-bg:#3a1c1a; --danger:#ff8a80; color-scheme:dark; }
* { box-sizing:border-box; }
body { margin:0; font-family: system-ui, "Hiragino Sans", "Yu Gothic", sans-serif; background:var(--bg); color:var(--ink); font-size:14px; line-height:1.6; }
header { position:sticky; top:0; z-index:5; background:color-mix(in srgb, var(--bg) 85%, transparent); backdrop-filter:blur(16px); padding:12px 16px; display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid var(--line); }
header h1 { margin:0; font-size:17px; }
header nav { display:flex; gap:14px; }
header a { color:var(--sub); font-size:13px; text-decoration:none; }
header a:hover { color:var(--ink); }
.wrap { max-width:760px; margin:0 auto; padding:14px 14px 90px; }
.card { background:var(--card); border-radius:20px; padding:16px; margin-bottom:12px; box-shadow:0 2px 10px rgba(0,0,0,.04); }
.card h2 { font-size:13px; color:var(--sub); margin:0 0 10px; font-weight:600; letter-spacing:.04em; }
.toast { position:fixed; left:50%; bottom:24px; transform:translateX(-50%); background:var(--ink); color:var(--bg); border-radius:999px; padding:10px 20px; font-weight:600; z-index:20; transition:opacity .4s; max-width:90vw; }
input[type=text], input[type=search], textarea { width:100%; padding:10px 12px; border:0; border-radius:14px; background:var(--bg); color:var(--ink); font:inherit; margin-bottom:8px; }
textarea { min-height:90px; resize:vertical; }
input[type=file] { font-size:13px; margin-bottom:8px; max-width:100%; }
button { background:var(--ink); color:var(--bg); border:0; border-radius:999px; padding:8px 18px; font:inherit; font-weight:600; cursor:pointer; }
button:disabled { opacity:.4; cursor:default; }
button.ghost { background:var(--bg); color:var(--ink); }
button.danger { background:var(--danger-bg); color:var(--danger); padding:6px 14px; font-size:13px; }
.tiles { display:grid; grid-template-columns:repeat(auto-fit, minmax(110px, 1fr)); gap:8px; margin-bottom:12px; }
.tile { background:var(--bg); border-radius:14px; padding:10px 12px; }
.tile b { display:block; font-size:20px; line-height:1.3; }
.tile span { font-size:12px; color:var(--sub); }
.bar { height:8px; border-radius:99px; background:var(--bg); overflow:hidden; margin:6px 0 4px; }
.bar i { display:block; height:100%; background:var(--ok); border-radius:99px; }
.bar i.warn { background:var(--warn); } .bar i.full { background:var(--danger); }
.small { font-size:12px; color:var(--sub); }
.actions { display:flex; gap:8px; flex-wrap:wrap; margin-top:10px; }
.counter { text-align:right; font-size:12px; color:var(--sub); margin:-4px 4px 6px; }
.tools { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:6px; }
.tools input[type=search] { flex:1 1 180px; margin:0; }
.chips { display:flex; gap:6px; flex-wrap:wrap; }
.chip { background:var(--bg); color:var(--ink); border-radius:999px; padding:5px 12px; font-size:12px; font-weight:600; }
.chip.on { background:var(--ink); color:var(--bg); }
.item { display:flex; gap:10px; padding:12px 0; align-items:flex-start; }
.item + .item { border-top:1px solid var(--line); }
.item[hidden] { display:none; }
.item.sel { background:color-mix(in srgb, var(--navy) 8%, transparent); margin:0 -8px; padding:12px 8px; border-radius:12px; }
.item input[type=checkbox] { width:18px; height:18px; margin-top:3px; flex:none; }
.main { flex:1; min-width:0; }
.meta { font-size:12px; color:var(--sub); display:flex; flex-wrap:wrap; gap:2px 8px; align-items:center; }
.meta .no { color:var(--ink); font-weight:700; }
.meta button.idbtn { background:none; color:var(--sub); padding:0; font-size:12px; font-weight:400; text-decoration:underline dotted; }
.badge { background:var(--navy); color:#fff; border-radius:999px; padding:1px 8px; font-size:11px; font-weight:700; }
.body { word-break:break-word; margin-top:2px; display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; cursor:pointer; }
.body.open { display:block; }
.thumb { display:block; margin-top:6px; }
.thumb img { max-height:90px; max-width:160px; border-radius:10px; display:block; }
.empty { text-align:center; color:var(--sub); padding:16px 0; }
.bulk { position:fixed; left:0; right:0; bottom:0; padding:10px 16px calc(10px + env(safe-area-inset-bottom)); background:color-mix(in srgb, var(--card) 92%, transparent); backdrop-filter:blur(16px); border-top:1px solid var(--line); display:flex; justify-content:center; align-items:center; gap:12px; z-index:10; }
.bulk[hidden] { display:none; }
</style>
</head>
<body>
<header>
  <h1>BBS 管理</h1>
  <nav><a href="index.php" target="_blank" rel="noopener">掲示板を開く</a><a href="admin.php?logout=1">ログアウト</a></nav>
</header>

<div class="wrap">

  <?php if ($notice !== ''): ?><div class="toast" id="toast"><?= h($notice) ?></div><?php endif; ?>

  <section class="card">
    <h2>状況</h2>
    <div class="tiles">
      <div class="tile"><b><?= count($posts) ?></b><span>投稿</span></div>
      <div class="tile"><b><?= $imageCount ?></b><span>画像</span></div>
      <div class="tile"><b><?= $subCount ?></b><span>通知登録</span></div>
    </div>
    <div class="small">画像の容量 <b><?= h(format_bytes($usage)) ?></b> / <?= h(format_bytes($limit)) ?>（<?= $pct ?>%）</div>
    <div class="bar"><i class="<?= $pct >= 95 ? 'full' : ($pct >= 80 ? 'warn' : '') ?>" style="width:<?= $pct ?>%"></i></div>
    <div class="actions">
      <form method="post" action="admin.php">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="prune">
        <button type="submit" class="ghost">今すぐ容量チェック</button>
      </form>
      <?php if ($subCount > 0): ?>
      <form method="post" action="admin.php">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="test_push">
        <button type="submit" class="ghost">テスト通知を送る</button>
      </form>
      <?php endif; ?>
    </div>
  </section>

  <section class="card">
    <h2>管理者として書き込む</h2>
    <form method="post" action="admin.php" enctype="multipart/form-data" id="postForm">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="post">
      <input type="text" name="name" maxlength="20" placeholder="名前（省略で「名無しさん」）" aria-label="名前">
      <textarea name="body" id="body" required maxlength="1000" placeholder="本文（Ctrl / ⌘ + Enter で送信）" aria-label="本文"></textarea>
      <div class="counter"><span id="cnt">0</span> / 1000</div>
      <input type="file" name="image" accept="image/jpeg,image/png,image/gif" aria-label="画像（任意・1枚まで）">
      <div><button type="submit" id="postBtn">書き込む</button></div>
    </form>
  </section>

  <section class="card">
    <h2>書き込み一覧（新しい順）</h2>
    <div class="tools">
      <input type="search" id="q" placeholder="名前・本文・IDで検索" aria-label="名前・本文・IDで検索">
      <div class="chips">
        <button type="button" class="chip on" data-f="all">すべて</button>
        <button type="button" class="chip" data-f="img">画像あり</button>
        <button type="button" class="chip" data-f="admin">管理者</button>
      </div>
    </div>
    <div class="small" id="info"></div>
    <?php if (empty($posts)): ?>
      <p class="empty">書き込みはまだありません。</p>
    <?php endif; ?>
    <form method="post" action="admin.php" id="bulkForm">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="delete_many">
      <?php for ($i = count($posts) - 1; $i >= 0; $i--): $p = $posts[$i]; ?>
      <div class="item" data-img="<?= !empty($p['image']) ? 1 : 0 ?>" data-admin="<?= !empty($p['is_admin']) ? 1 : 0 ?>" data-id="<?= h((string)($p['author_id'] ?? '')) ?>" data-text="<?= h(($p['name'] ?? '') . ' ' . ($p['body'] ?? '') . ' ' . ($p['author_id'] ?? '') . ' #' . ($p['no'] ?? '')) ?>">
        <input type="checkbox" name="ids[]" value="<?= h((string)$p['id']) ?>" aria-label="選択">
        <div class="main">
          <div class="meta">
            <span class="no">#<?= (int)$p['no'] ?></span>
            <span class="name"><?= h($p['name']) ?></span>
            <span><?= h($p['created']) ?></span>
            <?php if (!empty($p['is_admin'])): ?><span class="badge">管理者</span>
            <?php elseif (!empty($p['author_id'])): ?><button type="button" class="idbtn" title="このIDの投稿だけ表示">ID:<?= h($p['author_id']) ?></button><?php endif; ?>
            <?php if (empty($p['image']) && !empty($p['image_removed'])): ?><span>画像は削除済み</span><?php endif; ?>
          </div>
          <div class="body" title="クリックで全文表示"><?= nl2br(h($p['body'])) ?></div>
          <?php if (!empty($p['image'])): ?>
            <a class="thumb" href="uploads/<?= h($p['image']) ?>" target="_blank" rel="noopener"><img src="uploads/<?= h($p['image']) ?>" alt="投稿画像" loading="lazy"></a>
          <?php endif; ?>
        </div>
        <button type="submit" class="danger one" formaction="admin.php" name="id" value="<?= h((string)$p['id']) ?>" data-no="<?= (int)$p['no'] ?>">削除</button>
      </div>
      <?php endfor; ?>
      <div class="bulk" id="bulk" hidden>
        <span><b id="selN">0</b>件選択中</span>
        <button type="button" class="ghost" id="selAll">表示中をすべて選択</button>
        <button type="submit" class="danger" id="bulkDel">まとめて削除</button>
      </div>
    </form>
  </section>

</div>
<script>
(function () {
  var $ = function (s) { return document.querySelector(s); };
  var items = [].slice.call(document.querySelectorAll('.item'));
  var form = $('#bulkForm'), q = $('#q'), filter = 'all', idFilter = '';

  var t = $('#toast');
  if (t) setTimeout(function () { t.style.opacity = 0; setTimeout(function () { t.remove(); }, 500); }, 3500);

  // 投稿フォーム
  var body = $('#body');
  body.addEventListener('input', function () { $('#cnt').textContent = body.value.length; });
  body.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && !e.isComposing) $('#postForm').requestSubmit();
  });
  $('#postForm').addEventListener('submit', function () { $('#postBtn').disabled = true; });

  // 検索・絞り込み
  function apply() {
    var w = q.value.trim().toLowerCase().split(/\s+/).filter(Boolean), shown = 0;
    items.forEach(function (it) {
      var ok = (filter === 'all' || (filter === 'img' && it.dataset.img === '1') || (filter === 'admin' && it.dataset.admin === '1'))
        && (!idFilter || it.dataset.id === idFilter)
        && w.every(function (x) { return it.dataset.text.toLowerCase().indexOf(x) > -1; });
      it.hidden = !ok;
      if (ok) shown++;
    });
    $('#info').textContent = (idFilter ? 'ID:' + idFilter + ' で絞り込み中（もう一度押すと解除）　' : '') + shown + ' / ' + items.length + ' 件を表示';
    count();
  }
  q.addEventListener('input', apply);
  document.querySelectorAll('.chip').forEach(function (c) {
    c.onclick = function () {
      document.querySelectorAll('.chip').forEach(function (x) { x.classList.remove('on'); });
      c.classList.add('on'); filter = c.dataset.f; apply();
    };
  });
  document.querySelectorAll('.idbtn').forEach(function (b) {
    b.onclick = function () {
      var id = b.closest('.item').dataset.id;
      idFilter = idFilter === id ? '' : id; apply();
    };
  });
  document.querySelectorAll('.body').forEach(function (b) {
    b.onclick = function () { b.classList.toggle('open'); };
  });

  // 選択・まとめて削除
  function count() {
    var n = 0;
    items.forEach(function (it) {
      var c = it.querySelector('input[type=checkbox]');
      it.classList.toggle('sel', c.checked);
      if (c.checked) n++;
    });
    $('#selN').textContent = n;
    $('#bulk').hidden = n === 0;
  }
  form.addEventListener('change', count);
  $('#selAll').onclick = function () {
    items.forEach(function (it) { if (!it.hidden) it.querySelector('input[type=checkbox]').checked = true; });
    count();
  };
  form.addEventListener('submit', function (e) {
    var one = e.submitter && e.submitter.classList.contains('one');
    if (one) {
      // 1件削除は、選択状態に関係なくその投稿だけを消す
      if (!confirm('#' + e.submitter.dataset.no + ' を削除しますか？')) { e.preventDefault(); return; }
      form.elements.action.value = 'delete';
      form.querySelectorAll('input[type=checkbox]').forEach(function (c) { c.disabled = true; });
    } else if (!confirm($('#selN').textContent + '件の投稿を削除します。元に戻せません。よろしいですか？')) {
      e.preventDefault();
    }
  });
  window.addEventListener('pageshow', function () {
    form.elements.action.value = 'delete_many';
    form.querySelectorAll('input[type=checkbox]').forEach(function (c) { c.disabled = false; c.checked = false; });
    count();
  });
  apply();
})();
</script>
<!-- 日英・ホワイト/ダーク追従 -->
<script src="bbs-theme.js?v=20261223h"></script>
</body>
</html>