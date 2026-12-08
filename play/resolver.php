<?php
/**
 * 解析引擎：把非直链地址转换成可播放地址
 */

require_once __DIR__ . '/lib.php';

define('MP_HTTP_TIMEOUT', 8);

/**
 * HTTP 请求
 */
function mp_http($url, $timeout = MP_HTTP_TIMEOUT, $headers = array()) {
    $hdr = array_merge(array(
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        'Accept: */*',
        'Accept-Encoding: identity',
    ), $headers);

    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt_array($ch, array(
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 4,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => $hdr,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT      => 'Mozilla/5.0',
        ));
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false) return array('ok' => false, 'code' => 0, 'body' => '', 'err' => $err ?: '连接失败');
        return array('ok' => $code >= 200 && $code < 400, 'code' => $code, 'body' => $body, 'err' => '');
    }

    if (!ini_get('allow_url_fopen')) {
        return array('ok' => false, 'code' => 0, 'body' => '', 'err' => '服务器未启用 curl 且禁用了 allow_url_fopen');
    }

    $ctx = stream_context_create(array(
        'http' => array(
            'method' => 'GET',
            'header' => implode("\r\n", $hdr),
            'timeout' => $timeout,
            'ignore_errors' => true,
        ),
        'ssl' => array('verify_peer' => false, 'verify_peer_name' => false),
    ));
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) return array('ok' => false, 'code' => 0, 'body' => '', 'err' => '请求失败');
    return array('ok' => true, 'code' => 200, 'body' => $body, 'err' => '');
}

/** 按 a.b.c 路径取 JSON 值 */
function mp_jpath($data, $path) {
    if ($path === '' || $path === null) return null;
    $parts = explode('.', str_replace(array('[', ']'), array('.', ''), $path));
    $cur = $data;
    foreach ($parts as $p) {
        if ($p === '') continue;
        if (!is_array($cur)) return null;
        if (is_numeric($p) && isset($cur[(int)$p])) $cur = $cur[(int)$p];
        elseif (isset($cur[$p])) $cur = $cur[$p];
        else return null;
    }
    return $cur;
}

/**
 * 调用单个解析接口
 */
function mp_call_parser($p, $inputUrl, $timeout = MP_HTTP_TIMEOUT) {
    $type = isset($p['type']) ? $p['type'] : 'json';
    $api  = isset($p['api']) ? trim($p['api']) : '';
    $name = isset($p['name']) ? $p['name'] : '未命名';

    if ($type === 'direct' || $api === '') {
        return array('ok' => true, 'url' => $inputUrl, 'from' => 'direct', 'type' => mp_detect_type($inputUrl));
    }

    if (strpos($api, '{url}') !== false) {
        $req = str_replace('{url}', rawurlencode($inputUrl), $api);
    } else {
        $req = $api . (strpos($api, '?') === false ? '?' : '&') . 'url=' . rawurlencode($inputUrl);
    }

    $headers = array();
    if (!empty($p['header'])) {
        foreach (preg_split('/\r\n|\n|\r/', $p['header']) as $h) {
            $h = trim($h);
            if ($h !== '' && strpos($h, ':') !== false) $headers[] = $h;
        }
    }

    $res = mp_http($req, $timeout, $headers);
    if (!$res['ok']) {
        return array('ok' => false, 'err' => '请求失败 (HTTP ' . $res['code'] . ') ' . $res['err']);
    }

    $body = trim($res['body']);
    if ($body === '') return array('ok' => false, 'err' => '接口返回为空');

    /* ---- 文本类型 ---- */
    if ($type === 'text') {
        if (preg_match('#https?://[^\s"\'<>\\\\\)]+#i', $body, $m)) {
            $u = $m[0];
            return array('ok' => true, 'url' => $u, 'from' => $name, 'type' => mp_detect_type($u));
        }
        return array('ok' => false, 'err' => '返回中未找到播放地址');
    }

    /* ---- JSON 类型 ---- */
    $json = json_decode($body, true);
    if ($json === null) {
        $b2 = preg_replace('/^\xEF\xBB\xBF/', '', $body);
        $b2 = preg_replace('/^[\w$.]+\((.*)\)\s*;?\s*$/s', '$1', $b2);
        $json = json_decode($b2, true);
    }
    if ($json === null) {
        return array('ok' => false, 'err' => '返回不是有效 JSON');
    }

    $field = !empty($p['field']) ? $p['field'] : 'url';
    $val = mp_jpath($json, $field);

    // 兜底字段
    if (!is_string($val) || !preg_match('#^https?://#i', $val)) {
        foreach (array('url', 'data.url', 'data.play_url', 'data', 'play_url', 'src', 'm3u8', 'link', 'data.m3u8') as $f) {
            $t = mp_jpath($json, $f);
            if (is_string($t) && preg_match('#^https?://#i', $t)) { $val = $t; break; }
        }
    }

    if (!is_string($val) || !preg_match('#^(https?://|/)#i', $val)) {
        return array('ok' => false, 'err' => 'JSON 中未找到地址（字段：' . $field . '）');
    }

    return array('ok' => true, 'url' => $val, 'from' => $name, 'type' => mp_detect_type($val));
}

/**
 * 解析播放地址
 */
function mp_resolve($input, $config, $useParser = '') {
    $url = mp_normalize_url($input);
    if ($url === '') return array('ok' => false, 'err' => '地址为空或不合法');

    $parsers = isset($config['parsers']) ? $config['parsers'] : array();

    /* ---- 指定了接口：只走这一个 ---- */
    if ($useParser !== '') {
        $found = null;
        foreach ($parsers as $p) {
            if (isset($p['name']) && $p['name'] === $useParser) { $found = $p; break; }
        }
        if ($found === null) {
            return array('ok' => false, 'err' => '未找到解析接口：' . $useParser);
        }

        $r = mp_call_parser($found, $url);
        if ($r['ok']) { return $r; }

        // 指定了接口就绝不绕过：失败直接报错
        return array('ok' => false, 'err' => '解析接口失败：' . $r['err']);
    }

    /* ---- 未指定接口：按顺序尝试全部 ---- */
    if (empty($parsers)) {
        return array('ok' => false, 'err' => '后台尚未配置解析接口', 'need_parser' => true);
    }

    $errs = array();
    foreach ($parsers as $p) {
        if (isset($p['enable']) && !$p['enable']) continue;
        $pname = isset($p['name']) ? $p['name'] : '未命名';

        $r = mp_call_parser($p, $url);
        if ($r['ok']) { return $r; }
        $errs[] = $pname . ': ' . $r['err'];
    }

    // 接口全部失败：明确报错，不降级播放原始地址
    return array('ok' => false, 'err' => '所有解析接口均失败：' . implode('；', $errs), 'detail' => $errs);
}
