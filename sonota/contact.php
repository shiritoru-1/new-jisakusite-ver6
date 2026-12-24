<?php
declare(strict_types=1);

/* その他ページのお問い合わせフォーム送信先。
   GET ?action=token でCSRFトークンを発行し、POSTで受け付けて
   shiritoru@muse.ai と shiritoru1@gmail.com の両方へメールする。
   bot対策はBBSと同じ方式（CSRF＋honeypot＋表示後2秒未満拒否＋IPハッシュ連投制限）。 */

const CONTACT_TO = 'shiritoru@muse.ai, shiritoru1@gmail.com';
const CONTACT_FROM = 'contact@shiritoru.com';
const CONTACT_THROTTLE_FILE = __DIR__ . '/.contact-throttle.php';
const CONTACT_INTERVAL_SEC = 60;   // 同じIPからの連続送信はこの間隔まで
const CONTACT_BURST = 5;           // 1時間にこの件数まで
const CONTACT_WINDOW_SEC = 3600;

function contact_session_start(): void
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

function contact_json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

contact_session_start();

// トークン発行（フォーム表示時にJSから呼ばれる）
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if (($_GET['action'] ?? '') !== 'token') {
        contact_json(['ok' => false, 'error' => 'invalid'], 400);
    }
    if (empty($_SESSION['contact_csrf'])) {
        $_SESSION['contact_csrf'] = bin2hex(random_bytes(16));
    }
    $_SESSION['contact_shown_at'] = time();
    contact_json(['ok' => true, 'csrf' => $_SESSION['contact_csrf']]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    contact_json(['ok' => false, 'error' => 'invalid'], 405);
}

// bot・偽造送信対策: CSRFトークン、honeypot、表示直後の送信拒否
$tokenOk = !empty($_SESSION['contact_csrf'])
    && hash_equals($_SESSION['contact_csrf'], (string)($_POST['csrf'] ?? ''));
$honeypotOk = trim((string)($_POST['website'] ?? '')) === '';
$shownAt = (int)($_SESSION['contact_shown_at'] ?? 0);
$tooFast = $shownAt === 0 || time() - $shownAt < 2;
if (!$tokenOk || !$honeypotOk || $tooFast) {
    contact_json(['ok' => false, 'error' => 'bot'], 400);
}

$name = trim((string)($_POST['name'] ?? ''));
$email = trim((string)($_POST['email'] ?? ''));
$body = trim((string)($_POST['body'] ?? ''));

// ヘッダに入る可能性がある値（名前・メール）は改行を一切許さない
if (preg_match('/[\r\n]/', $name) || mb_strlen($name) > 100) {
    contact_json(['ok' => false, 'error' => 'invalid'], 400);
}
if ($email !== '' && (preg_match('/[\r\n]/', $email)
    || filter_var($email, FILTER_VALIDATE_EMAIL) === false
    || mb_strlen($email) > 254)) {
    contact_json(['ok' => false, 'error' => 'invalid'], 400);
}
if ($body === '' || mb_strlen($body) > 5000) {
    contact_json(['ok' => false, 'error' => 'invalid'], 400);
}

// IPごとの連投制限（IPそのものは保存せず、ハッシュだけ使う）
function contact_throttle(): bool
{
    $key = substr(hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '') . '|contact'), 0, 16);
    $fp = fopen(CONTACT_THROTTLE_FILE . '.lock', 'c');
    if ($fp === false) {
        return true; // ロックが取れない環境では送信自体は止めない
    }
    flock($fp, LOCK_EX);
    try {
        $now = time();
        $all = [];
        if (is_file(CONTACT_THROTTLE_FILE)) {
            $s = (string)file_get_contents(CONTACT_THROTTLE_FILE);
            $all = json_decode((string)substr($s, strpos($s, "\n") + 1), true) ?: [];
        }
        foreach ($all as $k => $times) {
            $all[$k] = array_values(array_filter(
                is_array($times) ? $times : [],
                fn ($t) => is_int($t) && $t > $now - CONTACT_WINDOW_SEC
            ));
            if (!$all[$k]) {
                unset($all[$k]);
            }
        }
        $mine = $all[$key] ?? [];
        $allowed = !($mine && $now - end($mine) < CONTACT_INTERVAL_SEC)
            && count($mine) < CONTACT_BURST;
        if ($allowed) {
            $mine[] = $now;
            $all[$key] = $mine;
        }
        file_put_contents(
            CONTACT_THROTTLE_FILE,
            "<?php exit; ?>\n" . json_encode($all),
            LOCK_EX
        );
        return $allowed;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

if (!contact_throttle()) {
    contact_json(['ok' => false, 'error' => 'wait'], 429);
}

mb_language('Japanese');
mb_internal_encoding('UTF-8');

$subject = '【しりとるのホームページ】お問い合わせ';
$lines = [
    'その他ページのお問い合わせフォームから送信されました。',
    '',
    '名前: ' . ($name !== '' ? $name : '（未入力）'),
    'メールアドレス: ' . ($email !== '' ? $email : '（未入力）'),
    '',
    '----- 本文 -----',
    $body,
    '----------------',
];
$mailBody = implode("\n", $lines) . "\n";

$headers = ['From: ' . CONTACT_FROM];
if ($email !== '') {
    $headers[] = 'Reply-To: ' . $email;
}

$sent = mb_send_mail(
    CONTACT_TO,
    $subject,
    $mailBody,
    implode("\r\n", $headers),
    '-f ' . CONTACT_FROM
);

if (!$sent) {
    contact_json(['ok' => false, 'error' => 'mail'], 500);
}

// 送信成功後はトークンを回して二重送信を防ぐ
$_SESSION['contact_csrf'] = bin2hex(random_bytes(16));
$_SESSION['contact_shown_at'] = time();

contact_json(['ok' => true]);
