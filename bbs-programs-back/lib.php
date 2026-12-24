<?php
declare(strict_types=1);

$GLOBALS['config'] = require __DIR__ . '/config.php';
date_default_timezone_set($GLOBALS['config']['timezone']);

define('BBS_DATA_DIR', __DIR__ . '/data');
define('BBS_DATA_FILE', BBS_DATA_DIR . '/posts.json');
define('BBS_COUNTER_FILE', BBS_DATA_DIR . '/counter.txt');
define('BBS_UPLOAD_DIR', __DIR__ . '/uploads');

class BbsException extends RuntimeException {}

function cfg(string $key)
{
    return $GLOBALS['config'][$key];
}

// セッションcookieの属性を明示する（httpsのときだけSecureを付ける）
function bbs_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function ensure_dirs(): void
{
    if (!is_dir(BBS_DATA_DIR)) {
        mkdir(BBS_DATA_DIR, 0755, true);
    }
    if (!is_dir(BBS_UPLOAD_DIR)) {
        mkdir(BBS_UPLOAD_DIR, 0755, true);
    }
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

// 本文を安全に表示する。URLはリンク、>>番号は返信リンクにする
function render_body(string $text): string
{
    $html = h($text);
    $html = preg_replace_callback(
        '~https?://[^\s<]+~u',
        fn ($m) => '<a href="' . $m[0] . '" target="_blank" rel="noopener noreferrer">' . $m[0] . '</a>',
        $html
    );
    $html = preg_replace_callback(
        '~&gt;&gt;(\d+)~',
        fn ($m) => '<a class="reply" href="#p' . $m[1] . '">&gt;&gt;' . $m[1] . '</a>',
        $html
    );
    return nl2br($html);
}

function with_lock(callable $fn)
{
    ensure_dirs();
    $fp = fopen(BBS_DATA_DIR . '/.lock', 'c');
    flock($fp, LOCK_EX);
    try {
        return $fn();
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function load_posts(): array
{
    if (!is_file(BBS_DATA_FILE)) {
        return [];
    }
    $posts = json_decode((string)file_get_contents(BBS_DATA_FILE), true);
    if (!is_array($posts)) {
        return [];
    }
    foreach ($posts as $i => $p) {
        if (!isset($p['no'])) {
            $posts[$i]['no'] = $i + 1;
        }
    }
    return array_values($posts);
}

function save_posts(array $posts): void
{
    ensure_dirs();
    $tmp = BBS_DATA_FILE . '.tmp';
    file_put_contents($tmp, json_encode(array_values($posts), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    rename($tmp, BBS_DATA_FILE);
}

// 投稿番号は削除しても振り直さない（ロック内で呼ぶこと）
function next_no(array $posts): int
{
    $n = is_file(BBS_COUNTER_FILE) ? (int)trim((string)file_get_contents(BBS_COUNTER_FILE)) : 0;
    foreach ($posts as $p) {
        $n = max($n, (int)$p['no']);
    }
    $n++;
    file_put_contents(BBS_COUNTER_FILE, (string)$n);
    return $n;
}

function image_storage_bytes(array $posts): int
{
    $total = 0;
    foreach ($posts as $p) {
        if (!empty($p['image'])) {
            $file = BBS_UPLOAD_DIR . '/' . $p['image'];
            if (is_file($file)) {
                $total += filesize($file);
            }
        }
    }
    return $total;
}

// 合計が上限を超えている間、古い投稿の画像から順に削除（投稿文は残す）
function prune_old_images(array &$posts): int
{
    $total = image_storage_bytes($posts);
    $removed = 0;
    foreach ($posts as $i => $p) {
        if ($total <= cfg('storage_limit_bytes')) {
            break;
        }
        if (empty($p['image'])) {
            continue;
        }
        $file = BBS_UPLOAD_DIR . '/' . $p['image'];
        if (is_file($file)) {
            $total -= filesize($file);
            unlink($file);
        }
        $posts[$i]['image'] = null;
        $posts[$i]['image_removed'] = true;
        $removed++;
    }
    return $removed;
}

// ----- 画像のメタデータ（撮影場所など）を取り除く -----

// EXIFから向き（1〜8）だけを読む。読めなければ1
function jpeg_exif_orientation(string $exif): int
{
    // $exif は "Exif\0\0" に続くTIFFデータ
    if (strlen($exif) < 14) return 1;
    $le = substr($exif, 0, 2) === 'II';
    if (!$le && substr($exif, 0, 2) !== 'MM') return 1;
    $u16 = fn (int $o) => unpack($le ? 'v' : 'n', substr($exif, $o, 2))[1] ?? 0;
    $u32 = fn (int $o) => unpack($le ? 'V' : 'N', substr($exif, $o, 4))[1] ?? 0;
    $ifd = $u32(4);
    if ($ifd + 2 > strlen($exif)) return 1;
    $n = min($u16($ifd), 64);
    for ($i = 0; $i < $n; $i++) {
        $e = $ifd + 2 + $i * 12;
        if ($e + 12 > strlen($exif)) break;
        if ($u16($e) === 0x0112) {
            $v = $u16($e + 8);
            return ($v >= 1 && $v <= 8) ? $v : 1;
        }
    }
    return 1;
}

// JPEGからEXIF・XMP・IPTC・コメントを削除（向きだけは残す）。画質は変わらない
function strip_jpeg_metadata(string $d): string
{
    $fail = fn () => throw new BbsException('画像を処理できませんでした');
    $len = strlen($d);
    if ($len < 4 || substr($d, 0, 2) !== "\xFF\xD8") $fail();
    $head = '';   // APP0（JFIF）
    $rest = '';
    $orientation = 1;
    $i = 2;
    while ($i < $len) {
        if ($d[$i] !== "\xFF") $fail();
        while ($i < $len && $d[$i] === "\xFF") $i++;   // パディング
        $m = ord($d[$i]);
        $i++;
        if ($m === 0xD8 || ($m >= 0xD0 && $m <= 0xD7) || $m === 0x01) {
            $rest .= "\xFF" . chr($m);
            continue;
        }
        if ($m === 0xD9) {
            $rest .= "\xFF\xD9";
            break;
        }
        if ($i + 2 > $len) $fail();
        $segLen = unpack('n', substr($d, $i, 2))[1];
        if ($segLen < 2 || $i + $segLen > $len) $fail();
        $seg = "\xFF" . chr($m) . substr($d, $i, $segLen);
        if ($m === 0xDA) {                       // 画像データ本体。以降はそのままコピー
            $rest .= "\xFF" . chr($m) . substr($d, $i);
            break;
        }
        if ($m === 0xE1) {
            $body = substr($d, $i + 2, $segLen - 2);
            if (str_starts_with($body, "Exif\0\0")) $orientation = jpeg_exif_orientation(substr($body, 6));
        } elseif ($m === 0xE0) {
            $head .= $seg;
        } elseif ($m === 0xE2 || $m === 0xEE || !($m >= 0xE1 && $m <= 0xEF || $m === 0xFE)) {
            $rest .= $seg;                       // ICCプロファイル・Adobe・画像構造に必要な部分は残す
        }
        $i += $segLen;
    }
    $exif = '';
    if ($orientation > 1) {
        $tiff = "MM\0\x2A\0\0\0\x08" . "\0\x01" . "\x01\x12\0\x03\0\0\0\x01" . pack('n', $orientation) . "\0\0" . "\0\0\0\0";
        $body = "Exif\0\0" . $tiff;
        $exif = "\xFF\xE1" . pack('n', strlen($body) + 2) . $body;
    }
    return "\xFF\xD8" . $head . $exif . $rest;
}

// PNGからEXIF・テキスト情報・更新日時のチャンクを削除
function strip_png_metadata(string $d): string
{
    $len = strlen($d);
    if ($len < 8 || substr($d, 0, 8) !== "\x89PNG\r\n\x1A\n") throw new BbsException('画像を処理できませんでした');
    $out = substr($d, 0, 8);
    $i = 8;
    while ($i + 12 <= $len) {
        $size = unpack('N', substr($d, $i, 4))[1];
        $type = substr($d, $i + 4, 4);
        $end = $i + 12 + $size;
        if ($end > $len) throw new BbsException('画像を処理できませんでした');
        if (!in_array($type, ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'], true)) {
            $out .= substr($d, $i, 12 + $size);
        }
        $i = $end;
        if ($type === 'IEND') break;
    }
    return $out;
}


// GIFからコメント・XMP等のメタデータを削除（アニメーションのループ指定は残す）
function strip_gif_metadata(string $d): string
{
    $fail = fn () => throw new BbsException('画像を処理できませんでした');
    $len = strlen($d);
    if ($len < 13 || !in_array(substr($d, 0, 6), ['GIF87a', 'GIF89a'], true)) $fail();
    $i = 13;
    if (ord($d[10]) & 0x80) {
        $i += 3 * (2 << (ord($d[10]) & 0x07));   // グローバルカラーテーブル
    }
    if ($i > $len) $fail();
    $out = substr($d, 0, $i);
    $subBlocks = function () use (&$i, $d, $len, $fail): string {
        $buf = '';
        while (true) {
            if ($i >= $len) $fail();
            $n = ord($d[$i]);
            $buf .= $d[$i];
            $i++;
            if ($n === 0) break;
            if ($i + $n > $len) $fail();
            $buf .= substr($d, $i, $n);
            $i += $n;
        }
        return $buf;
    };
    while ($i < $len) {
        $b = ord($d[$i]);
        if ($b === 0x3B) {                        // 終端
            $out .= $d[$i];
            break;
        }
        if ($b === 0x21) {                        // 拡張ブロック
            if ($i + 2 > $len) $fail();
            $label = ord($d[$i + 1]);
            $start = $i;
            $i += 2;
            $body = $subBlocks();
            $keep = $label === 0xF9;              // 描画制御（透過・待ち時間）は残す
            if ($label === 0xFF && preg_match('/^(NETSCAPE2\.0|ANIMEXTS1\.0)/', substr($body, 1))) {
                $keep = true;                     // ループ指定は残す（XMP等は落とす）
            }
            if ($keep) $out .= substr($d, $start, $i - $start);
            continue;
        }
        if ($b === 0x2C) {                        // 画像ブロック
            if ($i + 10 > $len) $fail();
            $start = $i;
            $packed = ord($d[$i + 9]);
            $i += 10;
            if ($packed & 0x80) {
                $i += 3 * (2 << ($packed & 0x07));   // ローカルカラーテーブル
            }
            if ($i >= $len) $fail();
            $i++;                                 // LZW最小コードサイズ
            $subBlocks();
            $out .= substr($d, $start, $i - $start);
            continue;
        }
        $fail();
    }
    return $out;
}

// ----- IPアドレスごとの連投制限（IPそのものは保存せず、ハッシュだけ使う） -----
// 許可されたら0を返して記録する。制限中なら待つべき秒数を返す
function ip_throttle(): int
{
    $interval = (int)cfg('post_interval_sec');
    $burst = 20;      // この件数まで
    $window = 600;    // 10分間に
    $key = substr(hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''), cfg('id_secret') . 'throttle'), 0, 16);
    $file = BBS_DATA_DIR . '/throttle.php';

    return with_lock(function () use ($interval, $burst, $window, $key, $file) {
        $now = time();
        $all = [];
        if (is_file($file)) {
            $s = (string)file_get_contents($file);
            $all = json_decode((string)substr($s, strpos($s, "\n") + 1), true) ?: [];
        }
        foreach ($all as $k => $times) {
            $all[$k] = array_values(array_filter($times, fn ($t) => $t > $now - $window));
            if (!$all[$k]) unset($all[$k]);
        }
        $mine = $all[$key] ?? [];
        $wait = 0;
        if ($mine && $now - end($mine) < $interval) {
            $wait = $interval - ($now - end($mine));
        } elseif (count($mine) >= $burst) {
            $wait = $mine[0] + $window - $now;
        }
        if ($wait <= 0) {
            $mine[] = $now;
            $all[$key] = array_slice($mine, -$burst);
            $wait = 0;
        }
        file_put_contents($file, "<?php exit; ?>\n" . json_encode($all), LOCK_EX);
        return $wait;
    });
}

function store_image(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new BbsException('画像のアップロードに失敗しました（サイズが大きすぎる可能性があります）');
    }
    if ($file['size'] > cfg('max_image_bytes')) {
        throw new BbsException('画像は20MB以下にしてください');
    }
    $info = @getimagesize($file['tmp_name']);
    if ($info === false) {
        throw new BbsException('画像ファイルではありません');
    }
    $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'];
    if (!isset($types[$info['mime']])) {
        throw new BbsException('対応していない形式です（JPEG・PNG・GIFのみ）');
    }
    $data = (string)file_get_contents($file['tmp_name']);
    if ($info['mime'] === 'image/jpeg') {
        $data = strip_jpeg_metadata($data);
    } elseif ($info['mime'] === 'image/png') {
        $data = strip_png_metadata($data);
    } elseif ($info['mime'] === 'image/gif') {
        $data = strip_gif_metadata($data);
    }
    $name = bin2hex(random_bytes(16)) . '.' . $types[$info['mime']];
    ensure_dirs();
    if (file_put_contents(BBS_UPLOAD_DIR . '/' . $name, $data) === false) {
        throw new BbsException('画像の保存に失敗しました');
    }
    return $name;
}

// 投稿を追加する（一般・管理者共通）
function add_post(string $name, string $body, ?array $file, bool $isAdmin, ?string $authorId = null): void
{
    $name = trim($name) === '' ? '名無しさん' : trim($name);
    $body = trim($body);

    if (mb_strlen($name) > cfg('max_name_len')) {
        throw new BbsException('名前が長すぎます');
    }
    if ($body === '') {
        throw new BbsException('本文を入力してください');
    }
    if (mb_strlen($body) > cfg('max_body_len')) {
        throw new BbsException('本文が長すぎます');
    }

    $image = null;
    if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $image = store_image($file);
    }

    with_lock(function () use ($name, $body, $image, $isAdmin, $authorId) {
        $posts = load_posts();
        $posts[] = [
            'id' => bin2hex(random_bytes(8)),
            'no' => next_no($posts),
            'name' => $name,
            'body' => $body,
            'image' => $image,
            'image_removed' => false,
            'is_admin' => $isAdmin,
            'author_id' => $authorId,
            'created' => date('Y-m-d H:i'),
        ];
        prune_old_images($posts);
        save_posts($posts);
    });
}

function delete_post_by_id(string $id): bool
{
    return with_lock(function () use ($id) {
        $posts = load_posts();
        foreach ($posts as $i => $p) {
            if ($p['id'] === $id) {
                if (!empty($p['image'])) {
                    $file = BBS_UPLOAD_DIR . '/' . $p['image'];
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
                array_splice($posts, $i, 1);
                save_posts($posts);
                return true;
            }
        }
        return false;
    });
}

function format_bytes(int $bytes): string
{
    if ($bytes >= 1024 ** 3) {
        return round($bytes / 1024 ** 3, 2) . ' GB';
    }
    if ($bytes >= 1024 ** 2) {
        return round($bytes / 1024 ** 2, 1) . ' MB';
    }
    return round($bytes / 1024, 1) . ' KB';
}