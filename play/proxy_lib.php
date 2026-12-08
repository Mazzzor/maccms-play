<?php
/**
 * 代理工具函数
 *
 * 被 index.php（生成代理地址）与 proxy.php（实际转发）共用。
 * 只放函数，不产生输出。
 */

/* ---------------- 地址编解码 ---------------- */

function mp_proxy_b64enc($s) {
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function mp_proxy_b64dec($s) {
    $s = strtr((string)$s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) $s .= str_repeat('=', 4 - $pad);
    $d = base64_decode($s, true);
    return $d === false ? '' : $d;
}

/* ---------------- 签名 ---------------- */

function mp_proxy_sign($url, $secret) {
    return substr(hash_hmac('sha256', 'proxy|' . $url, (string)$secret), 0, 20);
}

/** 生成一个走代理的同源地址 */
function mp_proxy_url($target, $secret) {
    return 'proxy.php?u=' . mp_proxy_b64enc($target)
         . '&sig=' . mp_proxy_sign($target, $secret);
}

/* ---------------- 地址解析 ---------------- */

/**
 * 把相对地址解析成绝对地址
 *
 * @param string $ref  清单里的原始地址
 * @param string $base 当前清单自身的绝对地址
 *
 * 四种形态：
 *   1. https://host/a.ts   绝对，原样
 *   2. //host/a.ts         协议相对，补协议
 *   3. /a.ts               根相对，落到域名根
 *   4. a.ts  ../a.ts       普通相对，基于清单所在目录
 */
function mp_proxy_abs($ref, $base) {
    $ref = trim((string)$ref);
    if ($ref === '') return $base;
    if (preg_match('#^https?://#i', $ref)) return $ref;

    $p = parse_url($base);
    if (!$p || empty($p['scheme']) || empty($p['host'])) return $ref;

    $origin = $p['scheme'] . '://' . $p['host']
            . (isset($p['port']) ? ':' . $p['port'] : '');

    // 协议相对
    if (substr($ref, 0, 2) === '//') {
        return $p['scheme'] . ':' . $ref;
    }

    // 根相对：基于域名根，与清单目录无关
    if ($ref[0] === '/') {
        return $origin . mp_proxy_clean_path($ref);
    }

    // 普通相对：基于清单所在目录
    $basePath = isset($p['path']) ? $p['path'] : '/';
    $dir = preg_replace('#[^/]*$#', '', $basePath);
    if ($dir === '') $dir = '/';

    return $origin . mp_proxy_clean_path($dir . $ref);
}

/** 归一化路径中的 ./ 与 ../ */
function mp_proxy_clean_path($path) {
    $query = '';
    if (($q = strpos($path, '?')) !== false) {
        $query = substr($path, $q);
        $path  = substr($path, 0, $q);
    }
    $stack = array();
    foreach (explode('/', $path) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') { if ($stack) array_pop($stack); continue; }
        $stack[] = $seg;
    }
    $lead = (isset($path[0]) && $path[0] === '/') ? '/' : '';
    return $lead . implode('/', $stack) . $query;
}

/* ---------------- 类型判断 ---------------- */

/** 是否 m3u8 清单 */
function mp_proxy_is_m3u8($url, $ctype = '') {
    if ($ctype !== '' && stripos($ctype, 'mpegurl') !== false) return true;
    $path = (string)parse_url($url, PHP_URL_PATH);
    return (bool)preg_match('#\.m3u8$#i', $path);
}

/** 分片的 MIME */
function mp_proxy_seg_type($url) {
    $path = (string)parse_url($url, PHP_URL_PATH);
    if (preg_match('#\.ts$#i', $path))  return 'video/mp2t';
    if (preg_match('#\.m4s$#i', $path)) return 'video/iso.segment';
    if (preg_match('#\.mp4$#i', $path)) return 'video/mp4';
    return 'application/octet-stream';
}
