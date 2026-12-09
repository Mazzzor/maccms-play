<?php
/**
 * 播放器
 *
 * 用法：index.php?url=播放地址&title=标题
 *
 * 参数：
 *   url     播放地址（必填），支持 Base64 / URL 编码
 *   title   影片标题
 *   poster  封面
 *   next    下一集
 *   pre     上一集
 *   parser  指定解析接口
 */

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/resolver.php';
require_once __DIR__ . '/proxy_lib.php';

$config = mp_load_config();

$rawUrl = mp_get(array('url', 'playurl', 'u'), '');
$title  = mp_get(array('title', 'name'), '');
$poster = mp_get(array('poster', 'pic'), '');
$next   = mp_get(array('next'), '');
$pre    = mp_get(array('pre'), '');
$parser = mp_get(array('parser'), '');

$url = mp_normalize_url($rawUrl);

/* ================= 地址校验 ================= */
$errorMsg = '';

if ($url === '') {
    $errorMsg = ($rawUrl !== '') ? '播放地址不合法' : '缺少播放地址参数';
}

/* ================= 解析 ================= */
$playUrl = ''; $playType = ''; $from = '';
if ($errorMsg === '') {
    $r = mp_resolve($url, $config, $parser);
    if ($r['ok']) {
        $playUrl  = $r['url'];
        $playType = $r['type'];
        $from     = $r['from'];
        if (!mp_safe_url($playUrl)) { $errorMsg = '解析结果地址不合法'; $playUrl = ''; }
    } else {
        $errorMsg = $r['err'];
        if (!empty($r['need_parser'])) {
            $errorMsg = '该地址需要解析，但尚未配置解析接口';
        }
    }

}
/**
 * 转成同源地址
 *
 * 片源常不带 CORS 头，或者是 http 片源放在 https 页面上被拦截。
 * 经本站中转一次就都解决了。
 */
$playerUrl = $playUrl;
if ($errorMsg === '' && $playUrl !== ''
    && preg_match('#^https?://#i', $playUrl)
    && !empty($config['proxy_secret'])) {
    $playerUrl = mp_proxy_url($playUrl, $config['proxy_secret']);
}

mp_log($url, $errorMsg === '', $from, $errorMsg);

/* ================= 输出 ================= */
$pageTitle = $title !== '' ? $title : $config['site_name'];

$jsCfg = array(
    'autoplay' => (bool)$config['autoplay'],
    'loop'     => (bool)$config['loop'],
);
$JF = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

$tpl = @file_get_contents(__DIR__ . '/player.html');
if ($tpl === false) {
    header('HTTP/1.1 500 Internal Server Error');
    exit('播放器模板缺失：player.html');
}

// 替换 hls.js 地址（支持相对路径）
$tpl = preg_replace(
    '#<script src="https://cdn\.jsdelivr\.net/npm/hls\.js@[^"]*"></script>#',
    '<script src="' . mp_esc($config['hls_cdn']) . '"></script>',
    $tpl, 1
);

$inject = '<script>' . "\n"
    . 'window.MACP_CONFIG = ' . json_encode($jsCfg, $JF) . ';' . "\n"
    . 'window.MACP_PARAMS = {' . "\n"
    . '  url:'    . json_encode($playerUrl, $JF) . ',' . "\n"
    . '  next:'   . json_encode($next, $JF) . ',' . "\n"
    . '  pre:'    . json_encode($pre, $JF) . ',' . "\n"
    . '  title:'  . json_encode($title, $JF) . ',' . "\n"
    . '  poster:' . json_encode($poster, $JF) . ',' . "\n"
    . '  type:'   . json_encode($playType, $JF) . "\n"
    . '};' . "\n";
if ($errorMsg !== '') {
    $inject .= 'window.MACP_ERROR = ' . json_encode($errorMsg, $JF) . ';' . "\n";
}
$inject .= '</script>';

$tpl = str_replace('</head>', $inject . "\n</head>", $tpl);
$tpl = str_replace('<title>M3Lite</title>', '<title>' . mp_esc($pageTitle) . '</title>', $tpl);
$tpl = str_replace(
    "cfg = readConfig();",
    "cfg = readConfig();\n    if (window.MACP_ERROR) { hideCenter(); showErr('无法播放', window.MACP_ERROR); return; }",
    $tpl
);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Content-Type-Options: nosniff');
echo $tpl;
