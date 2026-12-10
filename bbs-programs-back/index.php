<?php
session_start();
require __DIR__ . '/lib.php';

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

// 設定が未定義でも落ちないように読む
function opt(string $key, $default = null)
{
    try {
        $v = cfg($key);
        return ($v === null || $v === '') ? $default : $v;
    } catch (Throwable $e) {
        return $default;
    }
}

// ----- 書き込み処理 -----
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $now = time();
    $wait = cfg('post_interval_sec') - ($now - ($_SESSION['last_post'] ?? 0));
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
            $_SESSION['last_post'] = $now;
            flash('ok', '書き込みました');
        } catch (BbsException $e) {
            flash('err', $e->getMessage());
        }
    }
    header('Location: index.php#form');
    exit;
}

// ----- 背景画像（設定 background_image / background_dim） -----
// 例: 'background_image' => 'bg.jpg'  /  'https://example.com/bg.jpg'
$bgImage = 'background.jpg';   // ← ここにパスを直接書く
if ($bgImage !== '' && !preg_match('~^(https?:)?//[A-Za-z0-9_\-./%:@+~?=&#]+$|^[A-Za-z0-9_\-./%]+$~', $bgImage)) {
    $bgImage = ''; // 変な文字を含む指定は無効にする
}
$bgDim = (float)opt('background_dim', 0.5);
$bgDim = max(0.0, min(0.9, $bgDim));

// ----- 表示データ（新しい投稿を上に） -----
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$posts = load_posts();
$total = count($posts);
$perPage = cfg('posts_per_page');
$showAll = isset($_GET['all']);
$visible = ($showAll || $total <= $perPage) ? $total : $perPage;
$lastPost = $total > 0 ? $posts[$total - 1]['created'] : null;
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>BBS</title>
<style>
body {
  margin: 0;
  min-height: 100vh; /* 画面全体の高さを確保 */
  background-size: 40px 40px;
  background-image:
    linear-gradient(to right, #dadada 1px, transparent 1px),
    linear-gradient(to bottom, #dadada 1px, transparent 1px);
  background-color: #ffffff;
}

<?php if ($bgImage !== ''): ?>
/* 背景画像あり：方眼 → 暗幕 → 画像 の順に重ねる */
body {
  background-size: 40px 40px, 40px 40px, auto, cover;
  background-position: 0 0, 0 0, 0 0, center;
  background-repeat: repeat, repeat, no-repeat, no-repeat;
  background-attachment: scroll, scroll, fixed, fixed;
  background-color: #0e1020;
  background-image:
    linear-gradient(to right, rgba(255, 255, 255, .13) 1px, transparent 1px),
    linear-gradient(to bottom, rgba(255, 255, 255, .13) 1px, transparent 1px),
    linear-gradient(rgba(8, 10, 24, <?= $bgDim ?>), rgba(8, 10, 24, <?= $bgDim ?>)),
    url("<?= $bgImage ?>");
}
<?php endif; ?>

:root {
  --ink: #1d1d1f;
  --ink-2: #55575e;
  --ink-3: #85878f;
  --rule: #c4c4c8;
  --paper: #ffffff;
  --mark: #e8501c;
  --ok: #17754f;
  --err: #c0233a;
  --font: -apple-system, BlinkMacSystemFont, "SF Pro Display",
    "Hiragino Sans", "Noto Sans JP", sans-serif;
}

* { box-sizing: border-box; }
body {
  color: var(--ink);
  font-family: var(--font);
  font-weight: 400;
  font-size: 14px;
  line-height: 1.7;
  -webkit-font-smoothing: antialiased;
  -webkit-text-size-adjust: 100%;
}
a { color: var(--ink); text-underline-offset: 3px; }
a:hover { color: var(--mark); }
:focus-visible { outline: 2px solid var(--mark); outline-offset: 2px; }

/* 40px のマス目に合わせて配置する */
.layout {
  display: grid;
  grid-template-columns: 440px minmax(0, 1fr);
  min-height: 100vh;
}

/* ============ 左：投稿の間 ============ */
.side {
  position: sticky; top: 0;
  height: 100vh;
  overflow: hidden;
  border-right: 1px solid var(--ink);
}
.side-inner {
  height: 100%;
  overflow-y: auto;
  padding: 40px;
  display: flex; flex-direction: column; gap: 24px;
}

.midashi h1 {
  font-family: -apple-system, BlinkMacSystemFont, "SF Pro Display",
    "Hiragino Sans", "Noto Sans JP", sans-serif;
  font-size: 40px;
  font-weight: 300;
  letter-spacing: -0.01em;
  color: #1d1d1f;
  margin-top: 20px;
  line-height: 1.2;
  -webkit-font-smoothing: antialiased;
}
.midashi h1 { margin-bottom: 0; }
.desc { margin: 8px 0 0; font-size: 13px; color: var(--ink-2); line-height: 1.8; max-width: 32ch; }

.meta { display: flex; gap: 32px; font-size: 12px; color: var(--ink-3); }
.meta b { display: block; font-size: 20px; font-weight: 300; color: var(--ink); line-height: 1.4; }

.flash { margin: 0; padding: 8px 12px; font-size: 13px; background: var(--paper); border: 1px solid; }
.flash.ok { color: var(--ok); }
.flash.err { color: var(--err); }

/* 書き込み用紙 */
.composer {
  display: flex; flex-direction: column; gap: 16px;
  padding: 24px;
  background: var(--paper);
  border: 1px solid var(--ink);
}
.field { display: block; }
.field__label { display: block; font-size: 12px; color: var(--ink-2); margin-bottom: 4px; }
.field input[type=text], .field textarea {
  display: block; width: 100%;
  border: 1px solid var(--rule);
  border-radius: 0;
  background: var(--paper);
  font: inherit; font-size: 16px; font-weight: 300; color: var(--ink);
  padding: 8px 10px;
  outline: 0;
}
.field input[type=text]:focus, .field textarea:focus { border-color: var(--ink); outline: 2px solid var(--mark); outline-offset: -1px; }
.field textarea { min-height: 160px; resize: vertical; line-height: 1.8; }
.field input::placeholder, .field textarea::placeholder { color: #b5b7be; }
.field input[type=file] { width: 100%; font-size: 12px; color: var(--ink-2); }
.field input[type=file]::file-selector-button {
  margin-right: 10px; padding: 5px 12px;
  border: 1px solid var(--ink); border-radius: 0;
  background: var(--paper); color: var(--ink);
  font: inherit; font-size: 12px; cursor: pointer;
}
.notice { margin: 0; font-size: 12px; line-height: 1.7; color: var(--ink-3); }

.send {
  background: var(--ink); color: #fff;
  border: 1px solid var(--ink); border-radius: 0;
  padding: 11px 24px;
  font: inherit; font-size: 14px; letter-spacing: .08em;
  cursor: pointer;
}
.send:hover { background: var(--mark); border-color: var(--mark); }
.send:disabled { opacity: .5; cursor: default; }

/* ============ 右：記録 ============ */
.feed { min-width: 0; }
.feed-inner { max-width: 840px; padding: 80px 80px 160px; }

.count {
  display: flex; align-items: baseline; flex-wrap: wrap; gap: 4px 24px;
  margin: 0 0 40px;
  font-size: 12px; color: var(--ink-2);
}
.empty {
  padding: 40px; background: var(--paper); border: 1px solid var(--ink);
  color: var(--ink-2); font-weight: 300;
}

/* 投稿 = 一枚の記録票。左に番号欄、右に内容 */
.post {
  display: grid;
  grid-template-columns: 80px minmax(0, 1fr);
  background: var(--paper);
  border: 1px solid var(--ink);
  margin-bottom: 40px;
  scroll-margin-top: 40px;
}
.post:target { outline: 2px solid var(--mark); outline-offset: 3px; }

.no {
  display: block;
  padding: 12px 0;
  border-right: 1px solid var(--ink);
  text-align: center;
  font-size: 22px; font-weight: 300; line-height: 1.3;
  font-variant-numeric: tabular-nums;
  text-decoration: none;
}
.no:hover { color: var(--mark); }

.post-main { min-width: 0; }
.post-head {
  display: flex; flex-wrap: wrap; align-items: baseline; gap: 0 16px;
  padding: 8px 20px;
  border-bottom: 1px solid var(--rule);
  font-size: 12px; color: var(--ink-3);
}
.name { font-size: 14px; font-weight: 600; color: var(--ink); word-break: break-word; }
.id { color: var(--ink-2); }
.admin { color: var(--ink); }
.admin::before {
  content: ""; display: inline-block; width: 8px; height: 8px;
  margin-right: 6px; background: var(--mark);
}

.body {
  padding: 16px 20px 20px;
  font-size: 15px; line-height: 1.9;
  word-break: break-word;
}
.body a, a.reply { color: var(--ink); text-decoration: underline; }
.body a:hover, a.reply:hover { color: var(--mark); }

.post img {
  display: block; max-width: 100%; max-height: 320px; height: auto;
  margin: 0 20px 20px;
  border: 1px solid var(--ink);
}
.removed { display: block; margin: 0 20px 20px; font-size: 12px; color: var(--ink-3); }

<?php if ($bgImage !== ''): ?>
/* 背景画像あり：暗い地の上で文字が読めるようにする */
.midashi h1 { color: #fff; }
.desc, .count, .meta { color: rgba(255, 255, 255, .72); }
.meta b { color: #fff; }
.count a { color: #fff; }
.side { border-right-color: rgba(255, 255, 255, .4); }
.post, .composer, .empty { background: rgba(255, 255, 255, .95); }
<?php endif; ?>

/* ============ スマホ ============ */
@media (max-width: 860px) {
  .layout { grid-template-columns: minmax(0, 1fr); }
  .side { position: relative; height: auto; overflow: visible; border-right: 0; border-bottom: 1px solid var(--ink); }
  .side-inner { height: auto; overflow: visible; padding: 20px 20px 40px; }
  .composer { padding: 20px; }
  .field textarea { min-height: 130px; }
  .feed-inner { padding: 40px 20px 80px; }
  .post { grid-template-columns: minmax(0, 1fr); }
  .no { border-right: 0; border-bottom: 1px solid var(--ink); text-align: left; padding: 6px 20px; font-size: 18px; }
}
</style>
</head>
<body id="top">

<div class="layout">

  <!-- 左：投稿の間 -->
  <aside class="side" id="side">
    <div class="side-inner">
      <div class="midashi">
        <h1>BBS</h1>
        <p class="desc"><?= h(cfg('site_description')) ?></p>
      </div>

      <div class="meta">
        <span><b><?= $total ?></b>記録</span>
        <?php if ($lastPost): ?><span><b><?= h($lastPost) ?></b>最終更新</span><?php endif; ?>
      </div>

      <?php if ($flash): ?>
        <p class="flash <?= $flash['type'] === 'ok' ? 'ok' : 'err' ?>"><?= h($flash['msg']) ?></p>
      <?php endif; ?>

      <form class="composer" id="form" method="post" action="index.php" enctype="multipart/form-data">
        <label class="field">
          <span class="field__label">名前</span>
          <input type="text" name="name" maxlength="20" placeholder="名無しさん">
        </label>
        <label class="field">
          <span class="field__label">本文</span>
          <textarea name="body" required maxlength="1000"></textarea>
        </label>
        <label class="field">
          <span class="field__label">画像（任意・1枚まで）</span>
          <input type="file" name="image" accept="image/jpeg,image/png,image/gif">
        </label>
        <p class="notice">住所・電話番号・本名など、個人情報は書き込まないでください。</p>
        <button type="submit" class="send" id="sendBtn">書き込む</button>
      </form>
    </div>
  </aside>

  <!-- 右：記録 -->
  <main class="feed" id="feed">
    <div class="feed-inner">

      <?php if ($total > 0): ?>
        <div class="count">
          <span>新しい順</span>
          <?php if ($visible < $total): ?>
            <span>直近 <?= $visible ?> 件を表示中</span>
            <a href="index.php?all=1#top">すべて見る</a>
          <?php elseif ($showAll && $total > $perPage): ?>
            <a href="index.php#top">直近 <?= $perPage ?> 件に戻す</a>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="empty">まだ何も記録されていません。最初の言葉をどうぞ。</div>
      <?php endif; ?>

      <?php for ($i = $total - 1; $i >= $total - $visible; $i--): $p = $posts[$i]; ?>
        <article class="post" id="p<?= (int)$p['no'] ?>">
          <a class="no" href="#p<?= (int)$p['no'] ?>"><?= str_pad((string)(int)$p['no'], 3, '0', STR_PAD_LEFT) ?></a>

          <div class="post-main">
            <div class="post-head">
              <span class="name"><?= h($p['name']) ?></span>
              <?php if (!empty($p['author_id']) && empty($p['is_admin'])): ?>
                <span class="id">ID:<?= h($p['author_id']) ?></span>
              <?php endif; ?>
              <span class="date"><?= h($p['created']) ?></span>
              <?php if (!empty($p['is_admin'])): ?>
                <span class="admin" title="管理者による書き込みです">管理者</span>
              <?php endif; ?>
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

    </div>
  </main>

</div>

<script>
(function () {
  var formEl = document.getElementById('form');
  var btn = document.getElementById('sendBtn');
  if (!formEl || !btn) return;

  function resetSending() {
    formEl.dataset.sending = '';
    btn.disabled = false;
    btn.textContent = '書き込む';
  }

  // 戻る操作で復元された場合も送信状態を解除
  window.addEventListener('pageshow', resetSending);

  formEl.addEventListener('submit', function (e) {
    if (formEl.dataset.sending === '1') { e.preventDefault(); return; }
    if (!formEl.checkValidity()) return;
    formEl.dataset.sending = '1';
    btn.disabled = true;
    btn.textContent = '送信中…';

    // 送信に失敗した場合の保険：10秒後にボタンを戻す
    setTimeout(function () {
      if (formEl.dataset.sending === '1') resetSending();
    }, 10000);
  });
})();
</script>
</body>
</html>