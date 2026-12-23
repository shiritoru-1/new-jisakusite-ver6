<?php
/**
 * しりとる アクセスカウンター（自前）
 *
 * 使い方:
 *   POST counter.php?page=home   … 1カウントして結果をJSONで返す（重複・botは数えない）
 *   GET  counter.php?page=home   … 数えずに統計だけ返す（Fireタブレット等の表示用）
 *
 * page を変えれば他ページにも同じ仕組みで置けます（英数字と - _ のみ）。
 * データは public_html の外（../../counter-data/）に置き、作れなければ
 * counter/data/（.htaccessで直接アクセス禁止）にフォールバックします。
 */
declare(strict_types=1);

$config = require __DIR__ . '/config.php';
date_default_timezone_set($config['timezone'] ?? 'Asia/Tokyo');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$page = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_GET['page'] ?? 'home')) ?: 'home';
$isHit = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

// 他サイトから勝手にカウントを回されないよう、Origin/Referer がある場合は自サイトか確認
if ($isHit) {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $key) {
        if (!empty($_SERVER[$key])) {
            $refHost = parse_url($_SERVER[$key], PHP_URL_HOST);
            if ($refHost && $host && strcasecmp($refHost, $host) !== 0) {
                http_response_code(403);
                echo json_encode(['error' => 'forbidden origin']);
                exit;
            }
            break;
        }
    }
}

// --- データファイルの場所を決める ---
function dataDir(): string
{
    $outside = dirname(__DIR__, 2) . '/counter-data'; // public_html の外
    if (is_dir($outside) || @mkdir($outside, 0700, true)) {
        if (is_writable($outside)) return $outside;
    }
    $inside = __DIR__ . '/data';
    if (!is_dir($inside)) @mkdir($inside, 0700, true);
    return $inside;
}

$dir = dataDir();
$file = $dir . '/counter.json';
$lockFp = fopen($dir . '/counter.lock', 'c');
if ($lockFp) flock($lockFp, LOCK_EX);

$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));

$data = null;
if (is_file($file)) {
    $data = json_decode((string)file_get_contents($file), true);
}
if (!is_array($data) || !isset($data['pages'])) {
    $data = [
        'salt' => bin2hex(random_bytes(16)),
        'pages' => [],
    ];
}
if (!isset($data['pages'][$page])) {
    $data['pages'][$page] = [
        'total' => (int)($config['initial_count'] ?? 0),
        'daily' => [],            // 'Y-m-d' => その日のカウント
        'visitors' => [],         // 'Y-m-d' => [訪問者ハッシュ => true]（直近2日分だけ保持）
        'milestones' => $config['seed_milestones'] ?? [],
    ];
}
$p = &$data['pages'][$page];

$counted = false;
$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
$isBot = (bool)preg_match('/bot|crawl|spider|slurp|preview|headless|lighthouse|pingdom|uptime/i', $ua);

if ($isHit && !$isBot) {
    $mode = $config['count_mode'] ?? 'daily';
    $visitorHash = hash('sha256', ($data['salt'] ?? '') . '|' . $today . '|' . ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $ua);
    $cookieName = 'shr_counted_' . $page;
    $now = time();
    if ($mode === 'interval') {
        // 同じ訪問者の interval_seconds 以内の再アクセスは数えない
        $interval = max(1, (int)($config['interval_seconds'] ?? 30));
        $hash = hash('sha256', ($data['salt'] ?? '') . '|' . ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $ua);
        $lastServer = (int)($p['last_counted'][$hash] ?? 0);
        $lastCookie = (int)($_COOKIE[$cookieName] ?? 0);
        $shouldCount = ($now - max($lastServer, $lastCookie)) >= $interval;
    } elseif ($mode === 'every') {
        $shouldCount = true;
    } else { // daily
        $alreadyCookie = ($_COOKIE[$cookieName] ?? '') === $today;
        $alreadyIp = isset($p['visitors'][$today][$visitorHash]);
        $shouldCount = !$alreadyCookie && !$alreadyIp;
    }

    if ($shouldCount) {
        $p['total']++;
        $p['daily'][$today] = ($p['daily'][$today] ?? 0) + 1;
        $counted = true;

        // キリ番到達日を自動記録（「ここまでの道のり」用）
        $step = max(1, (int)($config['milestone_step'] ?? 100));
        if ($p['total'] % $step === 0) {
            $known = array_column($p['milestones'], 'count');
            if (!in_array($p['total'], $known, true)) {
                $p['milestones'][] = ['count' => $p['total'], 'date' => $today];
            }
        }
    }
    if ($mode === 'interval') {
        if ($counted) {
            $p['last_counted'][$hash] = $now;
            setcookie($cookieName, (string)$now, [
                'expires' => $now + 86400,
                'path' => '/',
                'samesite' => 'Lax',
            ]);
        }
    } else {
        $p['visitors'][$today][$visitorHash] = true;
        // Cookieでも二重カウントを防ぐ（当日中）
        setcookie($cookieName, $today, [
            'expires' => strtotime('tomorrow'),
            'path' => '/',
            'samesite' => 'Lax',
        ]);
    }
}

// 古い訪問者ハッシュと日別データ（直近90日より前）を掃除
foreach (array_keys($p['visitors'] ?? []) as $d) {
    if ($d < $yesterday) unset($p['visitors'][$d]);
}
foreach (($p['last_counted'] ?? []) as $h => $t) {
    if ($t < time() - 86400) unset($p['last_counted'][$h]);
}
foreach (array_keys($p['daily']) as $d) {
    if ($d < date('Y-m-d', strtotime('-90 days'))) unset($p['daily'][$d]);
}
usort($p['milestones'], fn($a, $b) => $a['count'] <=> $b['count']);

// 原子的に書き戻す
$tmp = $file . '.tmp';
file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
rename($tmp, $file);
if ($lockFp) { flock($lockFp, LOCK_UN); fclose($lockFp); }

// --- レスポンス ---
$total = (int)$p['total'];
$step = max(1, (int)($config['milestone_step'] ?? 100));
$nextMilestone = (int)(ceil(($total + 1) / $step) * $step);
// キリ番は100ごとだけ（milestone_step=100）。999や1111などのゾロ目は対象外。
$isKiriban = $total > 0 && $total % $step === 0;

$daily30 = [];
for ($i = 29; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $daily30[] = ['date' => $d, 'count' => (int)($p['daily'][$d] ?? 0)];
}

echo json_encode([
    'page' => $page,
    'total' => $total,
    'today' => (int)($p['daily'][$today] ?? 0),
    'yesterday' => (int)($p['daily'][$yesterday] ?? 0),
    'counted' => $counted,
    'is_kiriban' => $isKiriban,
    'next_milestone' => $nextMilestone,
    'until_next' => $nextMilestone - $total,
    'milestones' => $p['milestones'],
    'daily' => $daily30,
], JSON_UNESCAPED_UNICODE);
