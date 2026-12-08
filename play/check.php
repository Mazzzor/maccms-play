<?php
/**
 * 环境自检脚本
 * 上传后访问 check.php 可快速确认服务器环境是否满足要求。
 * 检查完建议删除本文件。
 */

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/resolver.php';

$config = mp_load_config();

$rows = array();

function mp_row(&$rows, $name, $ok, $detail = '', $level = '') {
    if ($level === '') $level = $ok ? 'ok' : 'err';
    $rows[] = array('name' => $name, 'ok' => $ok, 'detail' => $detail, 'level' => $level);
}

// PHP 版本
$ver = PHP_VERSION;
$verOk = version_compare($ver, '5.6.0', '>=');
mp_row($rows, 'PHP 版本', $verOk, $ver . ($verOk ? '' : '（需要 5.6+）'));

// 扩展
mp_row($rows, 'cURL', function_exists('curl_init'), function_exists('curl_init') ? '可用' : '不可用（回退到内置请求）');
mp_row($rows, 'mbstring', function_exists('mb_substr'), function_exists('mb_substr') ? '可用' : '不可用（自动降级）');
mp_row($rows, 'JSON', function_exists('json_encode'), '内置');

// 目录写入
$dirOk = is_writable(MP_DIR);
mp_row($rows, '目录可写', $dirOk, $dirOk ? '可写' : '不可写，请 chmod 777');

// 配置文件
$cfgExists = is_file(MP_CONFIG_FILE);
mp_row($rows, '配置文件', true, $cfgExists ? '已配置' : '首次访问 admin.php 时生成');

// 播放器模板
$tplOk = is_file(__DIR__ . '/player.html');
mp_row($rows, '播放器模板', $tplOk, $tplOk ? 'player.html 存在' : '缺失 player.html');


// 日志
$logSize = is_file(MP_LOG_FILE) ? round(filesize(MP_LOG_FILE) / 1024, 1) . ' KB' : '暂无';
mp_row($rows, '访问日志', true, $logSize . ' / 上限 ' . MP_LOG_KEEP . ' 条');

// 出网测试
$netOk = false; $netMsg = '';
if (function_exists('curl_init')) {
    $ch = curl_init();
    curl_setopt_array($ch, array(
        CURLOPT_URL => 'https://www.example.com',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_NOBODY => true,
    ));
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $netOk = $code > 0;
    $netMsg = $netOk ? 'HTTP ' . $code : '无法连接外网';
} else {
    $netMsg = '未安装 cURL，跳过';
}
mp_row($rows, '外网访问', $netOk, $netMsg);

// hls.js 本地化检查（未本地化只作提示，不算失败）
$hlsLocal = is_file(__DIR__ . '/hls.min.js');
mp_row($rows, 'hls.js 资源',
    true,
    $hlsLocal ? '本地文件已就位' : '使用 CDN（建议本地化）',
    $hlsLocal ? 'ok' : 'warn');

$allOk = true;
foreach ($rows as $r) {
    if (!$r['ok'] && in_array($r['name'], array('PHP 版本', '目录可写', '播放器模板'), true)) {
        $allOk = false;
    }
}
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>环境自检</title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{background:#0b0d12;color:#e8ecf4;min-height:100vh;display:flex;
 padding:40px 24px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC",sans-serif}
.wrap{width:100%;max-width:680px;margin:auto;background:#11151d;border:1px solid #1f2532;
 border-radius:16px;padding:28px 30px;box-shadow:0 8px 40px rgba(0,0,0,.35)}
h1{font-size:18px;margin-bottom:5px;font-weight:650}
.sub{font-size:12.2px;color:#8b95a8;margin-bottom:16px}
.banner{padding:11px 15px;border-radius:9px;font-size:12.8px;margin-bottom:14px;font-weight:500}
.banner.ok{background:rgba(53,208,127,.1);border:1px solid rgba(53,208,127,.3);color:#5ce4a0}
.banner.err{background:rgba(255,90,95,.1);border:1px solid rgba(255,90,95,.3);color:#ff8a8e}
.box{background:#161b24;border:1px solid #242b3a;border-radius:10px;overflow:hidden}
table{width:auto;min-width:100%;border-collapse:collapse;font-size:12.8px}
td{padding:10px 18px;border-bottom:1px solid rgba(255,255,255,.05)}
tr:last-child td{border-bottom:0}
.name{color:#b9c3d6;white-space:nowrap;padding-right:12px}
.detail{color:#8b95a8;font-size:12px;line-height:1.6;word-break:break-word;display:inline}
.badge{display:inline-block;font-size:11px;padding:2px 8px;border-radius:5px;font-weight:500;margin-right:8px}
.badge.ok{background:rgba(53,208,127,.14);color:#5ce4a0}
.badge.err{background:rgba(255,90,95,.14);color:#ff8a8e}
.badge.warn{background:rgba(240,169,46,.14);color:#f0a92e}
.tip{margin-top:14px;font-size:11.8px;color:#5d6678;line-height:1.7}
.tip code{background:#1b202b;padding:1px 5px;border-radius:4px;color:#8b95a8}
</style>
</head>
<body>
<div class="wrap">
  <h1>环境自检</h1>
  <div class="sub">M3Lite · 运行环境检查</div>

  <div class="banner <?php echo $allOk ? 'ok' : 'err'; ?>">
    <?php echo $allOk ? '环境正常，可以正常使用' : '存在必须解决的问题，请查看下方红色标记项'; ?>
  </div>

  <div class="box">
    <table>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td class="name"><?php echo mp_esc($r['name']); ?></td>
        <td>
          <?php
            $lvl = isset($r['level']) ? $r['level'] : ($r['ok'] ? 'ok' : 'err');
            $txt = $lvl === 'ok' ? '通过' : ($lvl === 'warn' ? '提示' : '注意');
          ?>
          <span class="badge <?php echo $lvl; ?>"><?php echo $txt; ?></span>
          <span class="detail"><?php echo mp_esc($r['detail']); ?></span>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>

  <div class="tip">
    检查完成后建议删除本文件 <code>check.php</code>。<br>
    如提示目录不可写，执行 <code>chmod 755 play</code> 或联系主机商。
  </div>
</div>
</body>
</html>
