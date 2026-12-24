<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

// 鍵と登録先は .php として保存（URLで直接開かれても中身が出ない）
function push_read(string $name): array
{
    $f = BBS_DATA_DIR . "/$name.php";
    if (!is_file($f)) return [];
    $s = (string)file_get_contents($f);
    return json_decode((string)substr($s, strpos($s, "\n") + 1), true) ?: [];
}

function push_write(string $name, array $data): void
{
    ensure_dirs();
    file_put_contents(BBS_DATA_DIR . "/$name.php", "<?php exit; ?>\n" . json_encode($data), LOCK_EX);
}

function b64u(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

// VAPID鍵は初回に自動生成
function vapid_keys(): array
{
    return with_lock(function () {
        $k = push_read('vapid');
        if ($k) return $k;
        $res = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($res, $pem);
        $ec = openssl_pkey_get_details($res)['ec'];
        $pub = "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $k = ['private' => $pem, 'public' => b64u($pub)];
        push_write('vapid', $k);
        return $k;
    });
}

// 既知のプッシュサービス以外には送らない
function push_allowed(string $url): bool
{
    $p = parse_url($url);
    return ($p['scheme'] ?? '') === 'https' && strlen($url) < 1000 && preg_match(
        '~(^|\.)(fcm\.googleapis\.com|push\.services\.mozilla\.com|push\.apple\.com|notify\.windows\.com)$~',
        $p['host'] ?? ''
    ) === 1;
}

function vapid_jwt(string $endpoint, string $pem): string
{
    $p = parse_url($endpoint);
    $data = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . b64u(json_encode([
        'aud' => $p['scheme'] . '://' . $p['host'],
        'exp' => time() + 3600,
        'sub' => 'https://' . ($_SERVER['HTTP_HOST'] ?? 'example.com'),
    ], JSON_UNESCAPED_SLASHES));
    openssl_sign($data, $der, $pem, OPENSSL_ALGO_SHA256);
    // DER形式の署名を r(32バイト)+s(32バイト) に変換
    $sig = '';
    $i = 2;
    for ($n = 0; $n < 2; $n++) {
        $len = ord($der[$i + 1]);
        $sig .= str_pad(ltrim(substr($der, $i + 2, $len), "\0"), 32, "\0", STR_PAD_LEFT);
        $i += 2 + $len;
    }
    return $data . '.' . b64u($sig);
}

// 本文なしのプッシュを全員に送る（内容は受信側が取りに来る）
function push_notify_all(string $skip = ''): void
{
    $subs = push_read('subs');
    if (!$subs) return;
    $k = vapid_keys();
    $mh = curl_multi_init();
    $handles = [];
    foreach ($subs as $url) {
        if ($url === $skip) continue;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '',
            CURLOPT_HTTPHEADER => ['TTL: 86400', 'Urgency: normal',
                'Authorization: vapid t=' . vapid_jwt($url, $k['private']) . ', k=' . $k['public']],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$url] = $ch;
    }
    do {
        curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh);
    } while ($running);
    $dead = [];
    foreach ($handles as $url => $ch) {
        if (in_array(curl_getinfo($ch, CURLINFO_HTTP_CODE), [404, 410], true)) $dead[] = $url;
        curl_multi_remove_handle($mh, $ch);
    }
    if ($dead) {
        with_lock(fn () => push_write('subs', array_values(array_diff(push_read('subs'), $dead))));
    }
}

// 投稿者を待たせないよう、画面の応答を返した後に送る
function push_notify_later(string $skip = ''): void
{
    register_shutdown_function(function () use ($skip) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try {
            push_notify_all($skip);
        } catch (Throwable $e) {
            error_log('push: ' . $e->getMessage());
        }
    });
}

// ----- ブラウザからの呼び出し -----
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (isset($_GET['key'])) {
        echo json_encode(['key' => vapid_keys()['public']]);
    } elseif (isset($_GET['latest'])) {
        $posts = load_posts();
        $p = end($posts);
        $lang = (($_COOKIE['shr-lang'] ?? '') === 'en') ? 'en' : 'ja';
        echo json_encode($p ? ['no' => $p['no'], 'name' => $p['name'], 'body' => mb_strimwidth($p['body'], 0, 100, '…', 'UTF-8'), 'lang' => $lang] : ['lang' => $lang]);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        $in = json_decode((string)file_get_contents('php://input'), true);
        $url = (string)($in['endpoint'] ?? '');
        if (!push_allowed($url)) {
            http_response_code(400);
            exit('{}');
        }
        // 購読枠の占有防止: 同じIPからの新規登録は5件まで、全体上限でも既存購読者を押し出さない
        $ipKey = substr(hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''), cfg('id_secret') . 'pushsub'), 0, 16);
        $result = with_lock(function () use ($url, $in, $ipKey) {
            $subs = push_read('subs');
            $owners = push_read('subs_ip');   // endpointのハッシュ => [IPハッシュ, 登録時刻]
            $epKey = hash('sha256', $url);
            if (!empty($in['remove'])) {
                unset($owners[$epKey]);
                push_write('subs', array_values(array_diff($subs, [$url])));
                push_write('subs_ip', $owners);
                return 200;
            }
            if (in_array($url, $subs, true)) {
                $owners[$epKey] = [$ipKey, $owners[$epKey][1] ?? time()];
                push_write('subs_ip', $owners);
                return 200;
            }
            $mine = 0;
            foreach ($owners as $o) {
                if (($o[0] ?? '') === $ipKey) $mine++;
            }
            if ($mine >= 5 || count($subs) >= 500) {
                return 429;
            }
            $subs[] = $url;
            $owners[$epKey] = [$ipKey, time()];
            push_write('subs', $subs);
            push_write('subs_ip', $owners);
            return 200;
        });
        http_response_code($result);
        echo $result === 200 ? '{"ok":true}' : '{}';
    } else {
        http_response_code(400);
        echo '{}';
    }
}
