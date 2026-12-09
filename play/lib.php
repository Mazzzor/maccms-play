<?php
/**
 * 公共库
 * 被 index.php（播放器）与 admin.php（后台）共同引用
 */

define('MP_DIR', __DIR__);
define('MP_CONFIG_FILE', MP_DIR . '/config.php');
define('MP_LOG_FILE', MP_DIR . '/access.log');
define('MP_LOG_KEEP', 200);   // 日志只保留最近 200 条

// ------------------------------------------------------------
// 配置
// ------------------------------------------------------------
function mp_default_config() {
    return array(
        'site_name'   => 'M3Lite',
        'autoplay'    => true,
        // 默认用同目录本地副本：CDN 在部分网络下不可达，会导致整页无法播放
        'hls_cdn'     => 'hls.min.js',
        'loop'        => false,
        'proxy_secret' => '',
        'parsers'     => array(),

        'admin_user'  => 'admin',
        'admin_pass'  => '',
    );
}

function mp_load_config() {
    $cfg = mp_default_config();
    if (is_file(MP_CONFIG_FILE)) {
        $saved = @include MP_CONFIG_FILE;
        if (is_array($saved)) $cfg = array_merge($cfg, $saved);
    }
    if (!isset($cfg['parsers']) || !is_array($cfg['parsers'])) $cfg['parsers'] = array();

    // 代理签名密钥：首次使用时生成一次
    if (empty($cfg['proxy_secret'])) {
        $cfg['proxy_secret'] = bin2hex(random_bytes(16));
        if (is_file(MP_CONFIG_FILE)) {
            $saved2 = @include MP_CONFIG_FILE;
            if (is_array($saved2)) {
                $saved2['proxy_secret'] = $cfg['proxy_secret'];
                mp_save_config($saved2);
            }
        }
    }

    return $cfg;
}

/**
 * 保存配置：原子写入 + 自动备份
 */
function mp_save_config($cfg) {
    $dir = dirname(MP_CONFIG_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    // 备份旧配置（保留最近 3 份）
    if (is_file(MP_CONFIG_FILE)) {
        $bak = MP_CONFIG_FILE . '.bak';
        @copy(MP_CONFIG_FILE, $bak);
    }

    $php = "<?php\n// 自动生成，请勿手工编辑\n// 生成时间：" . date('Y-m-d H:i:s') . "\nreturn " . var_export($cfg, true) . ";\n";
    $tmp = MP_CONFIG_FILE . '.tmp' . mt_rand(1000, 9999);

    if (@file_put_contents($tmp, $php, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, MP_CONFIG_FILE)) {
        @unlink($tmp);
        return false;
    }
    // PHP 7.3+ 可选：让 opcache 重新加载
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(MP_CONFIG_FILE, true);
    }
    return true;
}

// ------------------------------------------------------------
// 会话
// ------------------------------------------------------------
function mp_session() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $p = session_get_cookie_params();
    session_set_cookie_params(array(
        'lifetime' => 0,
        'path'     => $p['path'],
        'domain'   => $p['domain'],
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ));
    session_name('MPSESSID');
    @session_start();
}

function mp_logged_in() {
    mp_session();
    return !empty($_SESSION['mp_admin']);
}

function mp_csrf() {
    mp_session();
    if (empty($_SESSION['mp_csrf'])) $_SESSION['mp_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['mp_csrf'];
}

function mp_check_csrf() {
    mp_session();
    $t = isset($_POST['_csrf']) ? $_POST['_csrf'] : '';
    return !empty($_SESSION['mp_csrf']) && hash_equals($_SESSION['mp_csrf'], (string)$t);
}

// ------------------------------------------------------------
// URL 处理
// ------------------------------------------------------------
function mp_normalize_url($raw) {
    $raw = trim((string)$raw);
    if ($raw === '') return '';
    if (preg_match('#^(javascript|data|file|php|vbscript|about|blob):#i', $raw)) return '';

    // Base64（含 URL-safe 变体）
    if (!preg_match('#^https?://#i', $raw) && strlen($raw) > 12 && strlen($raw) % 4 === 0) {
        $d = base64_decode(strtr($raw, '-_', '+/'), true);
        if ($d !== false && preg_match('#^https?://#i', $d)) return $d;
    }
    // URL 编码
    if (stripos($raw, '%3a%2f%2f') !== false) {
        $d = urldecode($raw);
        if (preg_match('#^(javascript|data|file|php):#i', $d)) return '';
        if (preg_match('#^https?://#i', $d)) return $d;
    }
    return $raw;
}

function mp_safe_url($url) {
    if ($url === '' || !is_string($url)) return false;
    if (preg_match('#^(javascript|data|file|php|vbscript|about):#i', $url)) return false;
    if (!preg_match('#^(https?://|/)#i', $url)) return false;
    if (strpos($url, "
") !== false || strpos($url, "") !== false) return false;
    return true;
}

/**
 * 识别地址类型
 * 只认路径部分的扩展名，避免 ?type=m3u8 这类查询参数误判
 */
function mp_detect_type($url) {
    $path = parse_url($url, PHP_URL_PATH);
    if ($path === false || $path === null) $path = $url;
    $path = strtolower($path);

    if (preg_match('#\.m3u8$#', $path)) return 'm3u8';
    if (preg_match('#\.mp4$#',  $path)) return 'mp4';
    if (preg_match('#\.flv$#',  $path)) return 'flv';
    if (preg_match('#\.mpd$#',  $path)) return 'mpd';

    // 路径没有扩展名时，再退一步看是否以已知扩展名结尾（容错）
    $clean = strtolower(strtok($url, '?'));
    if (preg_match('#\.m3u8$#', $clean)) return 'm3u8';
    if (preg_match('#\.mp4$#',  $clean)) return 'mp4';
    if (preg_match('#\.flv$#',  $clean)) return 'flv';
    if (preg_match('#\.mpd$#',  $clean)) return 'mpd';

    return 'unknown';
}

// ------------------------------------------------------------
// 工具
// ------------------------------------------------------------
function mp_esc($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** 安全截断，避免 mbstring 缺失时致命错误 */
function mp_substr($s, $len) {
    if (function_exists('mb_substr')) return mb_substr($s, 0, $len, 'UTF-8');
    return substr($s, 0, $len);
}

function mp_get($keys, $default = '') {
    // 先按原样匹配
    foreach ((array)$keys as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '') return $_GET[$k];
        if (isset($_POST[$k]) && $_POST[$k] !== '') return $_POST[$k];
    }

    // 再按大小写不敏感匹配（兼容 URL、Url 这种写法）
    $want = array_map('strtolower', (array)$keys);
    foreach (array($_GET, $_POST) as $src) {
        foreach ($src as $k => $v) {
            if ($v !== '' && in_array(strtolower($k), $want, true)) return $v;
        }
    }

    return $default;
}

function mp_ip() {
    foreach (array('HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR') as $k) {
        if (!empty($_SERVER[$k])) return trim(explode(',', $_SERVER[$k])[0]);
    }
    return '';
}

/**
 * 记录访问日志
 * 只保留最近 MP_LOG_KEEP 条，超出自动裁掉最旧的
 */
function mp_log($url, $ok, $from, $err = '') {
    $line = json_encode(array(
        't'  => date('Y-m-d H:i:s'),
        'u'  => mp_substr($url, 200),
        'ok' => $ok ? 1 : 0,
        's'  => $from,
        'ip' => mp_ip(),
        'e'  => $err !== '' ? mp_substr($err, 100) : '',
    ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $fp = @fopen(MP_LOG_FILE, 'c+');
    if (!$fp) return;
    if (flock($fp, LOCK_EX)) {
        $content = stream_get_contents($fp);
        $lines = $content === '' ? array() : explode("\n", trim($content));
        $lines[] = $line;

        // 只保留最近 N 条
        if (count($lines) > MP_LOG_KEEP) {
            $lines = array_slice($lines, -MP_LOG_KEEP);
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, implode("\n", $lines) . "\n");
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
}

/**
 * 读取日志（文件本身只保留最近 N 条）
 */
function mp_read_log($limit = MP_LOG_KEEP) {
    if (!is_file(MP_LOG_FILE)) return array();
    $lines = @file(MP_LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines) return array();
    $lines = array_slice($lines, -$limit);

    $out = array();
    foreach ($lines as $l) {
        $r = json_decode($l, true);
        if (is_array($r)) $out[] = $r;
    }
    return array_reverse($out);
}

/**
 * 日志统计（总量/成功/今日）
 */
function mp_log_stats() {
    $st = array('total' => 0, 'ok' => 0, 'today' => 0);
    if (!is_file(MP_LOG_FILE)) return $st;
    $fp = @fopen(MP_LOG_FILE, 'r');
    if (!$fp) return $st;
    $today = date('Y-m-d');
    while (($l = fgets($fp)) !== false) {
        $l = trim($l);
        if ($l === '') continue;
        $st['total']++;
        $r = json_decode($l, true);
        if (is_array($r)) {
            if (!empty($r['ok'])) $st['ok']++;
            if (isset($r['t']) && strpos($r['t'], $today) === 0) $st['today']++;
        }
    }
    fclose($fp);
    return $st;
}

