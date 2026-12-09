<?php
/**
 * 后台管理
 * 首次访问进入初始化，之后为登录页；登录后进入管理面板。
 */

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/resolver.php';
mp_session();

$config = mp_load_config();
$msg = ''; $msgType = 'ok';
$act = isset($_GET['act']) ? $_GET['act'] : '';

/* ============================================================
 * 退出
 * ============================================================ */
if ($act === 'logout') {
    $_SESSION = array();
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header('Location: admin.php');
    exit;
}

/* ============================================================
 * 首次安装
 * 注意：admin_pass 为空时必须强制初始化，不信任任何残留会话。
 * ============================================================ */
$needSetup = ($config['admin_pass'] === '');

if ($needSetup) {
    // 清掉可能残留的登录态
    if (!empty($_SESSION['mp_admin'])) {
        unset($_SESSION['mp_admin']);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $u = trim(isset($_POST['user']) ? $_POST['user'] : 'admin');
        $p1 = isset($_POST['pass']) ? $_POST['pass'] : '';
        $p2 = isset($_POST['pass2']) ? $_POST['pass2'] : '';
        if ($u === '')              { $msg = '用户名不能为空'; $msgType = 'err'; }
        elseif (strlen($p1) < 6)    { $msg = '密码至少 6 位'; $msgType = 'err'; }
        elseif ($p1 !== $p2)        { $msg = '两次密码不一致'; $msgType = 'err'; }
        else {
            $config['admin_user'] = $u;
            $config['admin_pass'] = password_hash($p1, PASSWORD_DEFAULT);
            if (mp_save_config($config)) {
                $_SESSION['mp_admin'] = $u;
                header('Location: admin.php'); exit;
            }
            $msg = '配置写入失败，请检查 play 目录写权限'; $msgType = 'err';
        }
    }
    mp_render_auth('初始化后台', '首次使用，请设置管理员账号与密码', $msg, $msgType, true);
    exit;
}

/* ============================================================
 * 登录
 * ============================================================ */
if (!mp_logged_in()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $u = trim(isset($_POST['user']) ? $_POST['user'] : '');
        $p = isset($_POST['pass']) ? $_POST['pass'] : '';
        if ($u === $config['admin_user'] && password_verify($p, $config['admin_pass'])) {
            session_regenerate_id(true);
            $_SESSION['mp_admin'] = $u;
            header('Location: admin.php'); exit;
        }
        usleep(250000);
        $msg = '账号或密码错误'; $msgType = 'err';
    }
    mp_render_auth('登录', 'M3Lite 后台', $msg, $msgType, false);
    exit;
}

/* ============================================================
 * 已登录：处理操作
 * ============================================================ */
$csrf = mp_csrf();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!mp_check_csrf()) {
        $msg = '校验失败，请刷新重试'; $msgType = 'err';
    } else {
        $a = isset($_POST['act']) ? $_POST['act'] : '';

        /* ---- 基础设置 ---- */
        if ($a === 'save_basic') {
            $config['site_name'] = trim(isset($_POST['site_name']) ? $_POST['site_name'] : '');
            $config['hls_cdn']   = trim(isset($_POST['hls_cdn']) ? $_POST['hls_cdn'] : '');
            $config['autoplay']  = !empty($_POST['autoplay']);
            $config['loop']      = !empty($_POST['loop']);
            if ($config['site_name'] === '') $config['site_name'] = 'M3Lite';
            if (mp_save_config($config)) { $msg = '基础设置已保存'; }
            else { $msg = '保存失败：目录不可写'; $msgType = 'err'; }
            $config = mp_load_config();
        }

        /* ---- 修改密码 ---- */
        if ($a === 'save_password') {
            $o  = isset($_POST['old_pass']) ? $_POST['old_pass'] : '';
            $n1 = isset($_POST['new_pass']) ? $_POST['new_pass'] : '';
            $n2 = isset($_POST['new_pass2']) ? $_POST['new_pass2'] : '';
            if (!password_verify($o, $config['admin_pass'])) { $msg = '原密码错误'; $msgType = 'err'; }
            elseif (strlen($n1) < 6) { $msg = '新密码至少 6 位'; $msgType = 'err'; }
            elseif ($n1 !== $n2)     { $msg = '两次新密码不一致'; $msgType = 'err'; }
            else {
                $config['admin_pass'] = password_hash($n1, PASSWORD_DEFAULT);
                if (mp_save_config($config)) { $msg = '密码已修改'; }
                else { $msg = '保存失败'; $msgType = 'err'; }
            }
        }

        /* ---- 保存解析接口 ---- */
        if ($a === 'save_parser') {
            $idx = isset($_POST['idx']) ? (int)$_POST['idx'] : -1;
            $pp = array(
                'name'   => trim(isset($_POST['p_name']) ? $_POST['p_name'] : ''),
                'type'   => isset($_POST['p_type']) ? $_POST['p_type'] : 'json',
                'api'    => trim(isset($_POST['p_api']) ? $_POST['p_api'] : ''),
                'field'  => trim(isset($_POST['p_field']) ? $_POST['p_field'] : 'url'),
                'header' => trim(isset($_POST['p_header']) ? $_POST['p_header'] : ''),
                'enable' => !empty($_POST['p_enable']),
            );
            if (!in_array($pp['type'], array('json', 'text', 'direct'), true)) $pp['type'] = 'json';
            if ($pp['name'] === '') { $msg = '接口名称不能为空'; $msgType = 'err'; }
            elseif ($pp['type'] !== 'direct' && $pp['api'] === '') { $msg = '接口地址不能为空'; $msgType = 'err'; }
            elseif ($pp['type'] !== 'direct' && !preg_match('#^https?://#i', $pp['api'])) {
                $msg = '接口地址必须以 http:// 或 https:// 开头'; $msgType = 'err';
            }
            else {
                if (!is_array($config['parsers'])) $config['parsers'] = array();
                if ($idx >= 0 && isset($config['parsers'][$idx])) $config['parsers'][$idx] = $pp;
                else $config['parsers'][] = $pp;
                if (mp_save_config($config)) {
                    header('Location: admin.php?tab=parser&saved=1'); exit;
                }
                $msg = '保存失败'; $msgType = 'err';
            }
        }

        /* ---- 删除接口 ---- */
        if ($a === 'del_parser') {
            $idx = isset($_POST['idx']) ? (int)$_POST['idx'] : -1;
            if ($idx >= 0 && isset($config['parsers'][$idx])) {
                array_splice($config['parsers'], $idx, 1);
                mp_save_config($config);
            }
            header('Location: admin.php?tab=parser'); exit;
        }

        /* ---- 启用/停用 ---- */
        if ($a === 'toggle_parser') {
            $idx = isset($_POST['idx']) ? (int)$_POST['idx'] : -1;
            if ($idx >= 0 && isset($config['parsers'][$idx])) {
                $config['parsers'][$idx]['enable'] = empty($config['parsers'][$idx]['enable']);
                mp_save_config($config);
            }
            header('Location: admin.php?tab=parser'); exit;
        }

        /* ---- 测试接口 ---- */
        if ($a === 'test_parser') {
            $idx = isset($_POST['idx']) ? (int)$_POST['idx'] : -1;
            $t   = trim(isset($_POST['test_url']) ? $_POST['test_url'] : '');
            if ($idx >= 0 && isset($config['parsers'][$idx])) {
                if ($t === '') { $msg = '请填写测试地址'; $msgType = 'err'; }
                elseif (!preg_match('#^https?://#i', $t)) { $msg = '测试地址必须以 http:// 或 https:// 开头'; $msgType = 'err'; }
                else {
                    $t0 = microtime(true);
                    $r = mp_call_parser($config['parsers'][$idx], $t);
                    $ms = round((microtime(true) - $t0) * 1000);
                    if ($r['ok']) { $msg = '测试成功（' . $ms . 'ms）→ ' . $r['url']; $msgType = 'ok'; }
                    else { $msg = '测试失败（' . $ms . 'ms）→ ' . $r['err']; $msgType = 'err'; }
                }
            }
            $tab = 'parser';
        }

        /* ---- 清空日志 ---- */
        if ($a === 'clear_log') {
            @file_put_contents(MP_LOG_FILE, '');
            $msg = '日志已清空';
        }


    }
}

/* ============================================================
 * 统计
 * ============================================================ */
$stats = mp_log_stats();
$total = $stats['total'];
$okCount = $stats['ok'];
$todayCount = $stats['today'];
$logs = mp_read_log(200);

if (isset($_GET['saved']) && $msg === '') $msg = '已保存';

/* 当前标签页 */
$lastAct = isset($_POST['act']) ? $_POST['act'] : '';
if (isset($_GET['tab'])) {
    $tab = $_GET['tab'];
} elseif ($lastAct === 'test_parser') {
    $tab = 'parser';
} elseif ($lastAct === 'save_basic') {
    $tab = 'basic';
} elseif ($lastAct === 'save_security' || $lastAct === 'save_password') {
    $tab = 'security';
} elseif ($lastAct === 'clear_log') {
    $tab = 'log';
} else {
    $tab = 'overview';
}

$parsers = $config['parsers'];
$editIdx = isset($_GET['edit']) ? (int)$_GET['edit'] : -1;
$editParser = ($editIdx >= 0 && isset($parsers[$editIdx])) ? $parsers[$editIdx] : null;

$self = basename(__FILE__);
$playPage = 'index.php';

/* ============================================================
 * 渲染
 * ============================================================ */
function mp_render_auth($h, $sub, $msg, $msgType, $setup) {
    ?><!DOCTYPE html>
<html lang="zh-CN"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo mp_esc($h); ?></title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{min-height:100vh;display:grid;place-items:center;background:#0b0d12;padding:20px;
 font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC",sans-serif;color:#e8ecf4}
.card{width:100%;max-width:370px;background:#141821;border:1px solid #262c3a;border-radius:16px;padding:30px 26px}
h1{font-size:18px;margin-bottom:6px;font-weight:650}
.sub{font-size:12.5px;color:#8b95a8;margin-bottom:22px;line-height:1.7}
label{display:block;font-size:12.5px;color:#8b95a8;margin-bottom:7px}
input{width:100%;background:#1b202b;border:1px solid #262c3a;color:#e8ecf4;border-radius:9px;
 padding:11px 13px;font-size:13.5px;outline:none;margin-bottom:15px;font-family:inherit}
input:focus{border-color:#4f8cff;box-shadow:0 0 0 3px rgba(79,140,255,.14)}
button{width:100%;background:linear-gradient(135deg,#4f8cff,#6d7cff);color:#fff;border:0;
 padding:12px;border-radius:9px;font-size:14px;font-weight:600;cursor:pointer;font-family:inherit}
button:active{transform:scale(.98)}
.alert{font-size:12.5px;padding:10px 12px;border-radius:8px;margin-bottom:16px}
.alert.ok{background:rgba(53,208,127,.1);border:1px solid rgba(53,208,127,.28);color:#5ce4a0}
.alert.err{background:rgba(255,90,95,.1);border:1px solid rgba(255,90,95,.28);color:#ff8a8e}
</style></head><body>
<div class="card">
  <h1><?php echo mp_esc($h); ?></h1>
  <div class="sub"><?php echo mp_esc($sub); ?></div>
  <?php if ($msg): ?><div class="alert <?php echo $msgType; ?>"><?php echo mp_esc($msg); ?></div><?php endif; ?>
  <form method="post">
    <label>账号</label>
    <input type="text" name="user" value="admin" required autocomplete="username">
    <label>密码<?php echo $setup ? '（至少 6 位）' : ''; ?></label>
    <input type="password" name="pass" required autocomplete="<?php echo $setup ? 'new-password' : 'current-password'; ?>">
    <?php if ($setup): ?>
      <label>确认密码</label>
      <input type="password" name="pass2" required autocomplete="new-password">
    <?php endif; ?>
    <button type="submit"><?php echo $setup ? '完成设置并登录' : '登录'; ?></button>
  </form>
</div></body></html><?php
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>后台 · <?php echo mp_esc($config['site_name']); ?></title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
:root{--bg:#0b0d12;--panel:#141821;--panel2:#1b202b;--line:#262c3a;
 --txt:#e8ecf4;--dim:#8b95a8;--accent:#4f8cff;--ok:#35d07f;--err:#ff5a5f}
body{background:var(--bg);color:var(--txt);min-height:100vh;
 font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;
 -webkit-font-smoothing:antialiased}
a{color:inherit;text-decoration:none}
.wrap{max-width:1000px;margin:0 auto;padding:22px 20px 50px}

/* 顶栏 */
.top{display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap}
.logo{width:34px;height:34px;border-radius:10px;flex-shrink:0;
 background:linear-gradient(135deg,var(--accent),#8b5cf6);display:grid;place-items:center;
 font-weight:800;font-size:13px}
.tname{font-size:13.5px;font-weight:650;line-height:1.3}
.tsub{font-size:10.5px;color:var(--dim)}
.topright{margin-left:auto;display:flex;gap:8px;align-items:center}

/* 标签页 */
.tabs{display:flex;gap:4px;background:var(--panel);border:1px solid var(--line);
 border-radius:11px;padding:5px;margin-bottom:20px;overflow-x:auto;scrollbar-width:none}
.tabs::-webkit-scrollbar{display:none}
.tab{padding:8px 16px;border-radius:8px;font-size:12.5px;color:var(--dim);
 white-space:nowrap;transition:.14s}
.tab:hover{color:var(--txt);background:var(--panel2)}
.tab.on{background:rgba(79,140,255,.16);color:#9dbcff;font-weight:600}
@media (max-width:560px){
  .tab{padding:8px 10px;font-size:12px}
  .tabs{gap:2px;padding:4px}
}

.alert{padding:11px 15px;border-radius:9px;font-size:12.5px;margin-bottom:18px;
 line-height:1.6;word-break:break-all}
.alert.ok{background:rgba(53,208,127,.1);border:1px solid rgba(53,208,127,.28);color:#5ce4a0}
.alert.err{background:rgba(255,90,95,.1);border:1px solid rgba(255,90,95,.28);color:#ff8a8e}

.cards{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:18px}
@media(max-width:720px){.cards{grid-template-columns:repeat(2,1fr)}}
.stat{background:var(--panel);border:1px solid var(--line);border-radius:11px;padding:15px 16px}
.stat .k{font-size:11.5px;color:var(--dim);margin-bottom:6px}
.stat .v{font-size:21px;font-weight:700;font-variant-numeric:tabular-nums;letter-spacing:-.5px}
.stat .v small{font-size:11px;color:var(--dim);font-weight:500;margin-left:2px}

.box{background:var(--panel);border:1px solid var(--line);border-radius:11px;margin-bottom:16px;overflow:hidden}
.boxh{padding:13px 17px;border-bottom:1px solid var(--line);font-size:13px;font-weight:600;
 display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.boxh .hint{font-size:11.5px;color:var(--dim);font-weight:400}
.boxb{padding:17px}

.field{margin-bottom:15px}
.field:last-child{margin-bottom:0}
.field label{display:block;font-size:12.5px;color:#b9c3d6;margin-bottom:7px;font-weight:500}
.tip{font-size:11.5px;color:var(--dim);margin-top:6px;line-height:1.65}
input[type=text],input[type=password],input[type=number],textarea,select{
 width:100%;background:var(--panel2);border:1px solid var(--line);color:var(--txt);
 border-radius:8px;padding:9px 12px;font-size:13px;outline:none;font-family:inherit;transition:.14s}
input:focus,textarea:focus,select:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(79,140,255,.13)}
textarea{min-height:72px;resize:vertical;line-height:1.6;font-size:12.5px}
select{cursor:pointer}
.row2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
@media(max-width:640px){.row2{grid-template-columns:1fr}}

.field label.sw,label.sw{display:flex;align-items:center;gap:10px;cursor:pointer;
 user-select:none;padding:2px 0;margin-bottom:0;font-weight:400}
label.sw input[type=checkbox]{display:none;position:absolute;visibility:hidden}
.sw .tr{display:block;width:38px;height:21px;border-radius:999px;background:var(--panel2);
 border:1px solid var(--line);position:relative;transition:.2s;flex-shrink:0}
.sw .tr::after{content:"";position:absolute;top:2px;left:2px;width:15px;height:15px;
 border-radius:50%;background:#8b95a8;transition:.2s}
.sw input:checked~.tr{background:rgba(79,140,255,.22);border-color:var(--accent)}
.sw input:checked~.tr::after{transform:translateX(17px);background:var(--accent)}
.sw span.txt{font-size:12.5px;color:#b9c3d6}

.btn{background:linear-gradient(135deg,var(--accent),#6d7cff);color:#fff;border:0;border-radius:8px;
 padding:9px 19px;font-size:12.5px;font-weight:600;cursor:pointer;font-family:inherit;transition:.13s;
 display:inline-block;text-align:center}
.btn:active{transform:scale(.97)}
.btn.ghost{background:var(--panel2);border:1px solid var(--line);color:#c3cbd8}
.btn.danger{background:rgba(255,90,95,.14);border:1px solid rgba(255,90,95,.32);color:#ff8a8e}
.btn.sm{padding:5px 12px;font-size:11.5px;border-radius:6px}

table{width:100%;border-collapse:collapse;font-size:12.5px}
th{text-align:left;padding:10px 14px;color:var(--dim);font-weight:500;font-size:11.5px;
 border-bottom:1px solid var(--line);background:rgba(255,255,255,.015)}
td{padding:11px 14px;border-bottom:1px solid rgba(255,255,255,.04);vertical-align:middle}
tr:last-child td{border-bottom:0}
tr:hover td{background:rgba(255,255,255,.018)}
.mono{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:11.5px;
 color:#9aa5b8;word-break:break-all;display:block;max-width:400px}
@media(max-width:640px){.mono{max-width:160px}}
.badge{display:inline-block;font-size:10.5px;padding:2.5px 8px;border-radius:5px;font-weight:500}
.badge.ok{background:rgba(53,208,127,.14);color:#5ce4a0}
.badge.err{background:rgba(255,90,95,.14);color:#ff8a8e}
.badge.off{background:rgba(139,149,168,.14);color:#8b95a8}
.badge.on{background:rgba(79,140,255,.16);color:#9dbcff}

.empty{text-align:center;padding:40px 20px;color:var(--dim);font-size:13px;line-height:1.9}
.empty b{display:block;color:#b9c3d6;font-size:14px;margin-bottom:6px}

.code{background:#0e1117;border:1px solid var(--line);border-radius:8px;padding:12px 14px;
 font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:11.5px;color:#9aa5b8;
 overflow-x:auto;line-height:1.8;white-space:pre}
code{color:#9dbcff;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:11.5px}
</style>
</head>
<body>
<div class="wrap">

  <div class="top">
    <div class="logo">M</div>
    <div>
      <div class="tname"><?php echo mp_esc($config['site_name']); ?></div>
      <div class="tsub">播放器后台</div>
    </div>
    <div class="topright">
      <a class="btn sm ghost" href="<?php echo mp_esc($playPage); ?>?url=https://example.com/test.m3u8" target="_blank">预览播放器</a>
      <a class="btn sm ghost" href="?act=logout">退出</a>
    </div>
  </div>

  <div class="tabs">
    <a class="tab <?php echo $tab==='overview'?'on':''; ?>" href="?tab=overview">概览</a>
    <a class="tab <?php echo $tab==='basic'?'on':''; ?>" href="?tab=basic">基础设置</a>
    <a class="tab <?php echo $tab==='parser'?'on':''; ?>" href="?tab=parser">解析接口</a>
    <a class="tab <?php echo $tab==='security'?'on':''; ?>" href="?tab=security">修改密码</a>
    <a class="tab <?php echo $tab==='help'?'on':''; ?>" href="?tab=help">使用说明</a>
  </div>

<?php if ($msg): ?>
  <div class="alert <?php echo $msgType; ?>"><?php echo mp_esc($msg); ?></div>
<?php endif; ?>

<?php /* ---------- 概览 ---------- */ if ($tab === 'overview'): ?>
  <div class="cards">
    <div class="stat"><div class="k">累计请求</div><div class="v"><?php echo $total; ?></div></div>
    <div class="stat"><div class="k">今日请求</div><div class="v"><?php echo $todayCount; ?></div></div>
    <div class="stat"><div class="k">成功率</div><div class="v"><?php echo $total ? round($okCount/$total*100) : 0; ?><small>%</small></div></div>
    <div class="stat"><div class="k">解析接口</div><div class="v"><?php echo count($parsers); ?><small>个</small></div></div>
  </div>

  <div class="box">
    <div class="boxh">播放器地址 <span class="hint">传给苹果CMS 或直接访问</span></div>
    <div class="boxb">
      <?php
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
        $base = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
      ?>
      <div class="code"><?php echo mp_esc($scheme.'://'.$host.$base.'/index.php?url=播放地址'); ?></div>
      <div class="tip" style="margin-top:10px">完整示例：<code><?php echo mp_esc($scheme.'://'.$host.$base.'/index.php?url=https://cdn.example.com/movie.m3u8&title=影片名'); ?></code></div>
    </div>
  </div>

  <div class="box">
    <div class="boxh">系统状态
    </div>
    <div class="boxb">
      <table>
        <tbody>
          <tr><td style="width:120px;color:var(--dim)">PHP 版本</td><td><?php echo PHP_VERSION; ?></td></tr>
          <tr><td style="color:var(--dim)">cURL</td><td><?php echo function_exists('curl_init') ? '<span class="badge ok">可用</span>' : '<span class="badge off">不可用</span>'; ?></td></tr>
          <tr><td style="color:var(--dim)">mbstring</td><td><?php echo function_exists('mb_substr') ? '<span class="badge ok">可用</span>' : '<span class="badge off">不可用</span>'; ?></td></tr>
          <tr><td style="color:var(--dim)">配置可写</td><td><?php echo is_writable(MP_CONFIG_FILE) || is_writable(MP_DIR) ? '<span class="badge ok">是</span>' : '<span class="badge err">否</span>'; ?></td></tr>
          <tr><td style="color:var(--dim)">日志大小</td><td><?php echo is_file(MP_LOG_FILE) ? round(filesize(MP_LOG_FILE)/1024, 1).' KB' : '0 KB'; ?></td></tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="box">
    <div class="boxh">最近播放</div>
    <?php if (!$logs): ?>
      <div class="empty"><b>暂无记录</b>有访问后这里会显示</div>
    <?php else: ?>
    <table>
      <thead><tr><th style="width:120px">时间</th><th>地址</th><th style="width:70px">状态</th><th style="width:100px">来源</th></tr></thead>
      <tbody>
      <?php foreach (array_slice($logs, 0, 10) as $l): ?>
        <tr>
          <td style="color:var(--dim);white-space:nowrap"><?php echo mp_esc(isset($l['t']) ? substr($l['t'],5) : ''); ?></td>
          <td><span class="mono"><?php echo mp_esc(isset($l['u']) ? $l['u'] : ''); ?></span></td>
          <td><span class="badge <?php echo !empty($l['ok'])?'ok':'err'; ?>"><?php echo !empty($l['ok'])?'成功':'失败'; ?></span></td>
          <td style="color:var(--dim)"><?php echo mp_esc(isset($l['s']) && $l['s'] ? $l['s'] : 'direct'); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>

<?php /* ---------- 基础设置 ---------- */ elseif ($tab === 'basic'): ?>
  <form method="post">
    <input type="hidden" name="_csrf" value="<?php echo $csrf; ?>">
    <input type="hidden" name="act" value="save_basic">

    <div class="box">
      <div class="boxh">站点</div>
      <div class="boxb">
        <div class="field">
          <label>站点名称</label>
          <input type="text" name="site_name" value="<?php echo mp_esc($config['site_name']); ?>">
        </div>
        <div class="field">
          <label>hls.js 地址</label>
          <input type="text" name="hls_cdn" value="<?php echo mp_esc($config['hls_cdn']); ?>">
          <div class="tip">默认 <code>hls.min.js</code> = 同目录本地副本（随包提供，推荐）。<b>不要填 <code>/hls.min.js</code></b>（那是站点根，文件不在这里会 404，播放器会直接空白）。填完整 CDN 地址也可以，但部分网络下 CDN 不可达。</div>
        </div>
      </div>
    </div>

    <div class="box">
      <div class="boxh">播放行为</div>
      <div class="boxb">
        <div class="field">
          <label class="sw"><input type="checkbox" name="autoplay" value="1" <?php echo !empty($config['autoplay'])?'checked':''; ?>>
            <span class="tr"></span><span class="txt">自动播放</span></label>
        </div>
        <div class="field" style="margin-bottom:0">
          <label class="sw"><input type="checkbox" name="loop" value="1" <?php echo !empty($config['loop'])?'checked':''; ?>>
            <span class="tr"></span><span class="txt">循环播放</span></label>
          <div class="tip">播完自动重播（同时未设置下一集时）</div>
        </div>
      </div>
    </div>

    <button class="btn" type="submit">保存</button>
  </form>

<?php /* ---------- 解析接口 ---------- */ elseif ($tab === 'parser'): ?>
  <div class="box">
    <div class="boxh">接口列表 <a class="btn sm ghost" href="?tab=parser&edit=-1">＋ 新增</a></div>
    <?php if (!$parsers): ?>
      <div class="empty"><b>还没有解析接口</b>直链 m3u8 无需解析可直接播放<br>若片源是网页地址，请点击右上角新增</div>
    <?php else: ?>
    <table>
      <thead><tr><th>名称</th><th style="width:80px">类型</th><th>地址</th><th style="width:70px">状态</th><th style="width:170px">操作</th></tr></thead>
      <tbody>
      <?php foreach ($parsers as $i => $p): ?>
        <tr>
          <td style="font-weight:600"><?php echo mp_esc($p['name']); ?></td>
          <td><span class="badge on"><?php echo mp_esc($p['type']); ?></span></td>
          <td><span class="mono"><?php echo mp_esc(isset($p['api']) && $p['api'] ? $p['api'] : '-'); ?></span></td>
          <td><span class="badge <?php echo !empty($p['enable'])?'ok':'off'; ?>"><?php echo !empty($p['enable'])?'启用':'停用'; ?></span></td>
          <td style="white-space:nowrap">
            <a class="btn sm ghost" href="?tab=parser&edit=<?php echo $i; ?>">编辑</a>
            <form method="post" style="display:inline">
              <input type="hidden" name="_csrf" value="<?php echo $csrf; ?>">
              <input type="hidden" name="act" value="toggle_parser">
              <input type="hidden" name="idx" value="<?php echo $i; ?>">
              <button class="btn sm ghost"><?php echo !empty($p['enable'])?'停用':'启用'; ?></button>
            </form>
            <form method="post" style="display:inline">
              <input type="hidden" name="_csrf" value="<?php echo $csrf; ?>">
              <input type="hidden" name="act" value="del_parser">
              <input type="hidden" name="idx" value="<?php echo $i; ?>">
              <button class="btn sm danger" onclick="return confirm('确定删除？')">删</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>

  <div class="box">
    <div class="boxh"><?php echo $editParser ? '编辑：'.mp_esc($editParser['name']) : '新增接口'; ?></div>
    <div class="boxb">
      <form method="post">
        <input type="hidden" name="_csrf" value="<?php echo $csrf; ?>">
        <input type="hidden" name="act" value="save_parser">
        <input type="hidden" name="idx" value="<?php echo $editParser ? $editIdx : -1; ?>">

        <div class="row2">
          <div class="field">
            <label>名称</label>
            <input type="text" name="p_name" value="<?php echo $editParser?mp_esc($editParser['name']):''; ?>" placeholder="主解析">
          </div>
          <div class="field">
            <label>类型</label>
            <?php $ct = $editParser ? $editParser['type'] : 'json'; ?>
            <select name="p_type">
              <option value="json"   <?php echo $ct==='json'?'selected':''; ?>>JSON（返回 JSON）</option>
              <option value="text"   <?php echo $ct==='text'?'selected':''; ?>>文本（返回纯文本）</option>
              <option value="direct" <?php echo $ct==='direct'?'selected':''; ?>>直链（不请求）</option>
            </select>
          </div>
        </div>

        <div class="field">
          <label>接口地址</label>
          <input type="text" name="p_api" value="<?php echo $editParser?mp_esc($editParser['api']):''; ?>"
                 placeholder="https://api.example.com/parse?url={url}">
          <div class="tip">用 <code>{url}</code> 表示原始地址（自动 URL 编码）；不含占位符则自动以 <code>?url=</code> 拼接</div>
        </div>

        <div class="field">
          <label>结果字段（JSON 类型）</label>
          <input type="text" name="p_field" value="<?php echo $editParser?mp_esc($editParser['field']):'url'; ?>" placeholder="data.url">
          <div class="tip">播放地址在 JSON 中的路径，支持多层，如 <code>data.play.url</code></div>
        </div>

        <div class="field">
          <label>额外请求头（可选）</label>
          <textarea name="p_header" placeholder="Referer: https://example.com"><?php echo $editParser?mp_esc($editParser['header']):''; ?></textarea>
          <div class="tip">每行一个，格式 <code>Header-Name: value</code></div>
        </div>

        <div class="field">
          <label class="sw"><input type="checkbox" name="p_enable" value="1" <?php echo (!$editParser || !empty($editParser['enable']))?'checked':''; ?>>
            <span class="tr"></span><span class="txt">启用</span></label>
        </div>

        <button class="btn" type="submit">保存</button>
        <?php if ($editParser): ?><a class="btn ghost" href="?tab=parser" style="margin-left:8px">取消</a><?php endif; ?>
      </form>
    </div>
  </div>

  <?php if ($editParser): ?>
  <div class="box">
    <div class="boxh">测试该接口</div>
    <div class="boxb">
      <form method="post">
        <input type="hidden" name="_csrf" value="<?php echo $csrf; ?>">
        <input type="hidden" name="act" value="test_parser">
        <input type="hidden" name="idx" value="<?php echo $editIdx; ?>">
        <div class="field">
          <label>测试地址</label>
          <input type="text" name="test_url" placeholder="https://example.com/video/123.html">
        </div>
        <button class="btn ghost" type="submit">执行测试</button>
      </form>
    </div>
  </div>
  <?php endif; ?>

<?php /* ---------- 密码 ---------- */ elseif ($tab === 'security'): ?>
  <div class="box">
    <div class="boxh">修改密码</div>
    <div class="boxb">
      <form method="post">
        <input type="hidden" name="_csrf" value="<?php echo $csrf; ?>">
        <input type="hidden" name="act" value="save_password">
        <div class="row2">
          <div class="field"><label>原密码</label><input type="password" name="old_pass" required></div>
          <div class="field"></div>
          <div class="field"><label>新密码</label><input type="password" name="new_pass" required></div>
          <div class="field"><label>确认新密码</label><input type="password" name="new_pass2" required></div>
        </div>
        <button class="btn" type="submit">修改密码</button>
      </form>
    </div>
  </div>

<?php /* ---------- 帮助 ---------- */ else: ?>
  <div class="box">
    <div class="boxh">播放器调用</div>
    <div class="boxb">
      <div class="code">index.php?url=播放地址
index.php?url=播放地址&title=标题
index.php?url=播放地址&parser=接口名</div>
      <div style="margin-top:14px">
        <table>
          <tbody>
            <tr><td style="width:100px"><code>url</code></td><td>播放地址，必填，支持 Base64 / URL 编码</td></tr>
            <tr><td><code>title</code></td><td>影片标题</td></tr>
            <tr><td><code>poster</code></td><td>封面图</td></tr>
            <tr><td><code>next</code></td><td>下一集，播完自动跳转</td></tr>
            <tr><td><code>pre</code></td><td>上一集</td></tr>
            <tr><td><code>parser</code></td><td>指定解析接口</td></tr>
            <tr><td><code>exp</code> / <code>sig</code></td><td>签名参数（开启后必填）</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="box">
    <div class="boxh">接入苹果CMS</div>
    <div class="boxb">
      <div class="field">
        <label>在播放页模板中嵌入</label>
        <div class="code">&lt;iframe src="/play/index.php?url={$obj.vod_play_url}&title={$obj.vod_name}"
  width="100%" height="100%" frameborder="0"
  allowfullscreen allow="autoplay;fullscreen"&gt;&lt;/iframe&gt;</div>
      </div>
    </div>
  </div>

  <div class="box">
    <div class="boxh">解析接口示例</div>
    <div class="boxb">
      <div class="field">
        <label>JSON 类型</label>
        <div class="code">地址：https://api.example.com/parse?url={url}
字段：data.url

返回：
{"code":1,"data":{"url":"https://cdn.example.com/x.m3u8"}}</div>
      </div>
      <div class="field">
        <label>文本类型</label>
        <div class="code">地址：https://api.example.com/get?url={url}

返回（纯文本）：
https://cdn.example.com/x.m3u8</div>
      </div>
    </div>
  </div>

  <div class="box">
    <div class="boxh">常见问题</div>
    <div class="boxb">
      <div class="field"><label>播放器空白</label><div class="tip" style="margin-top:0">hls.js 加载失败。把 hls.min.js 放到 play 目录，基础设置里填 <code>hls.min.js</code></div></div>
      <div class="field"><label>提示需要解析</label><div class="tip" style="margin-top:0">传入的不是直链，到「解析接口」添加规则</div></div>
      <div class="field"><label>音质差、声音闷</label><div class="tip" style="margin-top:0">片源编码问题（音频码率过低），播放器无法修复，需换片源</div></div>
      <div class="field"><label>配置存在哪</label><div class="tip" style="margin-top:0">同目录的 <code>config.php</code>，请定期备份</div></div>
    </div>
  </div>

<?php endif; ?>

</div>
</body>
</html>
