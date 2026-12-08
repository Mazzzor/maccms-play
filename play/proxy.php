<?php
/**
 * 同源代理
 *
 * 用途：
 *   把远端片源转成本站同源地址，解决两件事
 *   1. 片源没开 CORS，浏览器 XHR 被拦
 *   2. 页面是 https 而片源是 http，被混合内容规则拦
 *
 * 用法：
 *   proxy.php?u=<base64url(远端地址)>&sig=<签名>
 *
 * 设计要点：
 *   - m3u8 必须完整读取后重写里面的地址（不然 hls.js 拿到的分片地址是坏的）
 *   - 分片直接边收边发，不缓冲整个文件，避免大文件吃爆内存
 *   - 透传 Range，保证拖动进度可用
 */

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/proxy_lib.php';

$config = mp_load_config();
$secret = isset($config['proxy_secret']) ? (string)$config['proxy_secret'] : '';

$target = mp_proxy_b64dec(isset($_GET['u']) ? $_GET['u'] : '');
$sig    = isset($_GET['sig']) ? (string)$_GET['sig'] : '';

function proxy_fail($code, $msg) {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    echo $msg;
    exit;
}

/* ---------------- 校验 ---------------- */

if ($target === '')                        proxy_fail(400, 'missing u');
if (!preg_match('#^https?://#i', $target)) proxy_fail(400, 'scheme not allowed');
if (strpos($target, "\n") !== false
 || strpos($target, "\r") !== false)       proxy_fail(400, 'bad url');
if ($secret === '' || !hash_equals(mp_proxy_sign($target, $secret), $sig)) {
    proxy_fail(403, 'bad signature');
}

/* ---------------- 请求远端 ---------------- */

$headers = array(
    'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
        . '(KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
    'Accept: */*',
    'Accept-Encoding: identity',
);
// 透传 Range，拖动进度才正常
if (!empty($_SERVER['HTTP_RANGE'])) {
    $headers[] = 'Range: ' . $_SERVER['HTTP_RANGE'];
}

$respCode = 0;
$respType = '';
$body     = '';
$isM3u8   = mp_proxy_is_m3u8($target);

/**
 * 公共响应头
 * 同源场景下这些是冗余的，但跨域直连时必需，留着无害
 */
function proxy_headers($type) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
    header('Access-Control-Allow-Headers: *');
    header('Access-Control-Expose-Headers: Content-Length, Content-Range, Accept-Ranges');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . $type);
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/* ---------------- m3u8：读完重写 ---------------- */

if ($isM3u8) {
    $ch = curl_init();
    curl_setopt_array($ch, array(
        CURLOPT_URL            => $target,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respCode, &$respType) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) $respCode = (int)$m[1];
            elseif (stripos($line, 'content-type:') === 0)     $respType = trim(substr($line, 13));
            return strlen($line);
        },
    ));
    $body = curl_exec($ch);
    if ($body === false) {
        $err = curl_error($ch);
        curl_close($ch);
        proxy_fail(502, 'upstream: ' . $err);
    }
    curl_close($ch);

    if ($respCode >= 400) proxy_fail($respCode, 'upstream returned ' . $respCode);

    // 逐行重写：每条地址都换成走本代理的地址
    $out = array();
    foreach (preg_split('/\r\n|\n|\r/', $body) as $line) {
        $t = trim($line);
        if ($t === '') { $out[] = ''; continue; }

        // 标签行里的 URI="..."（密钥、初始化段、备用音轨等）
        if ($t[0] === '#') {
            $line = preg_replace_callback('/URI="([^"]*)"/i', function ($m) use ($target, $secret) {
                $abs = mp_proxy_abs($m[1], $target);
                return 'URI="' . htmlspecialchars(mp_proxy_url($abs, $secret), ENT_QUOTES, 'UTF-8') . '"';
            }, $line);
            $out[] = $line;
            continue;
        }

        // 分片或子清单（包括主清单 STREAM-INF 的下一行）
        $out[] = mp_proxy_url(mp_proxy_abs($t, $target), $secret);
    }
    $body = implode("\n", $out);

    proxy_headers('application/vnd.apple.mpegurl');
    header('Cache-Control: no-store');   // 清单不能缓存，否则改了源还拿旧的
    header('Content-Length: ' . strlen($body));
    echo $body;
    exit;
}

/* ---------------- 分片：流式透传 ---------------- */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
header('Access-Control-Allow-Headers: *');
header('Access-Control-Expose-Headers: Content-Length, Content-Range, Accept-Ranges');
header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . mp_proxy_seg_type($target));
header('Cache-Control: public, max-age=300');

$sent = false;

$ch = curl_init();
curl_setopt_array($ch, array(
    CURLOPT_URL            => $target,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => 0,
    // 边收边发，不在内存里攒整个文件
    CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$sent, &$respCode) {
        if (!$sent) {
            $code = $respCode ? $respCode : 200;
            http_response_code($code);
            $sent = true;
        }
        echo $chunk;
        return strlen($chunk);
    },
    CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respCode) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) $respCode = (int)$m[1];
        return strlen($line);
    },
));

$ok  = curl_exec($ch);
$err = curl_error($ch);
curl_close($ch);

if ($ok === false && !$sent) {
    proxy_fail(502, 'upstream: ' . $err);
}
