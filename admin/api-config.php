<?php
// admin/api-config.php - API / 接入配置（API查询接口 + 企业微信回调）
header('Content-Type: text/html; charset=utf-8');

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$auth = new Auth();
if (!$auth->isLoggedIn()) {
    header('Location: login.php');
    exit();
}
$admin = $auth->getCurrentAdmin();

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf_token'];

$config_file = __DIR__ . '/../includes/config.php';
$cache_dir   = __DIR__ . '/../cache';

$message = '';
$error = '';

/** 把一组常量写入 config.php：备份 -> 替换/插入 -> 语法校验 -> 失败回滚 */
function updateConfigConstants($config_file, array $values) {
    $content = file_get_contents($config_file);
    if ($content === false) {
        throw new Exception('无法读取配置文件');
    }
    $backup = $config_file . '.bak-' . date('Ymd-His');
    if (!copy($config_file, $backup)) {
        throw new Exception('无法备份配置文件');
    }
    $new = $content;
    foreach ($values as $name => $value) {
        $line = "define('$name', " . var_export((string)$value, true) . ");";
        $pattern = "/define\(\s*'" . preg_quote($name, '/') . "'\s*,\s*(?:'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"|[^)]*)\);/";
        if (preg_match($pattern, $new)) {
            $new = preg_replace_callback($pattern, function () use ($line) { return $line; }, $new, 1);
        } else {
            // 常量不存在则追加到文件末尾（去掉结尾关闭标签再补回）
            $trimmed = rtrim($new);
            if (substr($trimmed, -2) === '?'.'>') {
                $trimmed = rtrim(substr($trimmed, 0, -2));
            }
            $new = $trimmed . "\n" . $line . "\n";
        }
    }
    // 语法校验（TOKEN_PARSE 会抛 ParseError）
    try {
        token_get_all($new, TOKEN_PARSE);
    } catch (ParseError $e) {
        throw new Exception('新配置语法校验失败，未写入：' . $e->getMessage());
    }
    if (file_put_contents($config_file, $new) === false) {
        copy($backup, $config_file);
        throw new Exception('无法写入配置文件，已回滚');
    }
    return $backup;
}

function logAdminAction($cache_dir, $action, $username) {
    $line = date('Y-m-d H:i:s') . ' admin=' . $username . ' action=' . $action
          . ' ip=' . ($_SERVER['REMOTE_ADDR'] ?? '-') . "\n";
    @file_put_contents($cache_dir . '/api-admin.log', $line, FILE_APPEND);
}

function tailLog($file, $lines = 20) {
    if (!is_file($file)) return [];
    $all = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($all === false) return [];
    return array_slice($all, -$lines);
}


/** 调用 NapCat WebUI API（仅本机 127.0.0.1:6099，token 存 config 常量，不出服务器） */
function napcatApi($path, $payload = []) {
    $base = defined('NAPCAT_WEBUI_URL') ? NAPCAT_WEBUI_URL : 'http://127.0.0.1:6099';
    $token = defined('NAPCAT_WEBUI_TOKEN') ? NAPCAT_WEBUI_TOKEN : '';
    if ($token === '') return null;
    $call = function ($url, $data, $credential = null) {
        $ch = curl_init($url);
        $headers = ['Content-Type: application/json'];
        if ($credential) $headers[] = 'Authorization: Bearer ' . $credential;
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        return $resp === false ? null : json_decode($resp, true);
    };
    // Credential 缓存到 session（WebUI 登录有频率限制，不能每次轮询都重新登录）
    $credential = $_SESSION['napcat_credential'] ?? null;
    if (!$credential || time() - (int)($_SESSION['napcat_credential_at'] ?? 0) > 3000) {
        $login = $call($base . '/api/auth/login', ['hash' => hash('sha256', $token . '.napcat')]);
        $credential = $login['data']['Credential'] ?? null;
        if (!$credential) return null;
        $_SESSION['napcat_credential'] = $credential;
        $_SESSION['napcat_credential_at'] = time();
    }
    $result = $call($base . $path, $payload, $credential);
    if (!$result || ($result['code'] ?? -1) !== 0) {
        unset($_SESSION['napcat_credential'], $_SESSION['napcat_credential_at']);
        return null;
    }
    return $result['data'] ?? [];
}

function qqLoginState() {
    $status = napcatApi('/api/QQLogin/CheckLoginStatus');
    if ($status === null) {
        return ['reachable' => false, 'isLogin' => false, 'uin' => '', 'nick' => '', 'qrcodeurl' => ''];
    }
    $info = !empty($status['isLogin']) ? napcatApi('/api/QQLogin/GetQQLoginInfo') : null;
    return [
        'reachable' => true,
        'isLogin' => !empty($status['isLogin']),
        'uin' => (string)($info['uin'] ?? ''),
        'nick' => (string)($info['nick'] ?? ''),
        'qrcodeurl' => (string)($status['qrcodeurl'] ?? ''),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'CSRF 校验失败，请刷新页面后重试。';
    } elseif ($action === 'reveal_api_key') {
        // 仅登录管理员 + CSRF 才能取回完整密钥（页面源码不预填）
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['key' => defined('API_KEY') ? API_KEY : '']);
        exit();
    } elseif ($action === 'regen_api_key') {
        try {
            $newKey = bin2hex(random_bytes(24));
            updateConfigConstants($config_file, ['API_KEY' => $newKey]);
            logAdminAction($cache_dir, 'regen_api_key', $admin['username']);
            $message = 'API 密钥已重新生成，旧密钥立即失效。请点击「显示」查看新密钥并更新调用方。';
            // 本次请求内常量仍是旧值，刷新页面后显示新状态
            header('Location: api-config.php?msg=' . urlencode($message));
            exit();
        } catch (Exception $e) {
            $error = '重新生成失败: ' . $e->getMessage();
        }
    } elseif ($action === 'save_wecom') {
        try {
            $values = [
                'WECOM_CORP_ID'       => trim($_POST['wecom_corp_id'] ?? ''),
                'WECOM_AGENT_ID'      => trim($_POST['wecom_agent_id'] ?? ''),
                'WECOM_ALLOWED_USERS' => trim($_POST['wecom_allowed_users'] ?? ''),
            ];
            // 密钥类字段留空 = 不修改
            foreach (['wecom_secret' => 'WECOM_SECRET', 'wecom_token' => 'WECOM_TOKEN',
                      'wecom_aes_key' => 'WECOM_ENCODING_AES_KEY'] as $field => $const) {
                $v = trim($_POST[$field] ?? '');
                if ($v !== '') {
                    $values[$const] = $v;
                }
            }
            if (isset($values['WECOM_ENCODING_AES_KEY'])
                && !preg_match('/^[A-Za-z0-9]{43}$/', $values['WECOM_ENCODING_AES_KEY'])) {
                throw new Exception('EncodingAESKey 必须是 43 位字母数字');
            }
            updateConfigConstants($config_file, $values);
            logAdminAction($cache_dir, 'save_wecom', $admin['username']);
            $message = '企业微信配置已保存。现在去企微后台填入相同的 Token / EncodingAESKey 并保存验签。';
            header('Location: api-config.php?msg=' . urlencode($message));
            exit();
        } catch (Exception $e) {
            $error = '保存失败: ' . $e->getMessage();
        }
    } elseif ($action === 'qq_status' || $action === 'qq_refresh_qr') {
        header('Content-Type: application/json; charset=utf-8');
        if ($action === 'qq_refresh_qr') {
            napcatApi('/api/QQLogin/RefreshQRcode');
        }
        echo json_encode(qqLoginState(), JSON_UNESCAPED_UNICODE);
        exit();
    } elseif ($action === 'save_qq') {
        try {
            updateConfigConstants($config_file, [
                'QQ_ALLOWED_USERS'  => trim($_POST['qq_allowed_users'] ?? ''),
                'QQ_ALLOWED_GROUPS' => trim($_POST['qq_allowed_groups'] ?? ''),
            ]);
            logAdminAction($cache_dir, 'save_qq_whitelist', $admin['username']);
            header('Location: api-config.php?msg=' . urlencode('QQ扫码机器人白名单已保存，桥接服务下条消息起生效。'));
            exit();
        } catch (Exception $e) {
            $error = '保存失败: ' . $e->getMessage();
        }
    } elseif ($action === 'save_qqbot') {
        try {
            $values = ['QQBOT_APP_ID' => trim($_POST['qqbot_app_id'] ?? '')];
            $secret = trim($_POST['qqbot_secret'] ?? '');
            if ($secret !== '') {
                $values['QQBOT_SECRET'] = $secret;
            }
            updateConfigConstants($config_file, $values);
            logAdminAction($cache_dir, 'save_qqbot', $admin['username']);
            header('Location: api-config.php?msg=' . urlencode('QQ官方机器人配置已保存。现在去 QQ 开放平台填回调地址并保存验证。'));
            exit();
        } catch (Exception $e) {
            $error = '保存失败: ' . $e->getMessage();
        }
    }
}
if (isset($_GET['msg'])) {
    $message = (string)$_GET['msg'];
}

// 当前状态（密钥只判断是否已设置，不输出明文）
$api_key_set   = defined('API_KEY') && API_KEY !== '' && API_KEY !== 'changeme';
$wecom_corp    = defined('WECOM_CORP_ID') ? WECOM_CORP_ID : '';
$wecom_agent   = defined('WECOM_AGENT_ID') ? WECOM_AGENT_ID : '';
$wecom_allowed = defined('WECOM_ALLOWED_USERS') ? WECOM_ALLOWED_USERS : '';
$wecom_secret_set = defined('WECOM_SECRET') && WECOM_SECRET !== '';
$wecom_token_set  = defined('WECOM_TOKEN') && WECOM_TOKEN !== '';
$wecom_aes_set    = defined('WECOM_ENCODING_AES_KEY') && WECOM_ENCODING_AES_KEY !== '';
$wecom_ready = $wecom_corp !== '' && $wecom_token_set && $wecom_aes_set;

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '');
$query_url  = $base . '/api/query.php';
$wecom_url  = $base . '/api/wecom.php';
$qqbot_url  = $base . '/api/qqbot.php';


$qq_allowed_users  = defined('QQ_ALLOWED_USERS') ? QQ_ALLOWED_USERS : '';
$qq_allowed_groups = defined('QQ_ALLOWED_GROUPS') ? QQ_ALLOWED_GROUPS : '';
$qqbot_app_id      = defined('QQBOT_APP_ID') ? QQBOT_APP_ID : '';
$qqbot_secret_set  = defined('QQBOT_SECRET') && QQBOT_SECRET !== '';
$qqbot_ready       = $qqbot_app_id !== '' && $qqbot_secret_set;
$qq_state          = qqLoginState();
$bridge_ok = false;
$ch = curl_init('http://172.17.0.1:3010/');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3]);
$bridge_ok = curl_exec($ch) !== false && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
curl_close($ch);

$api_log   = tailLog($cache_dir . '/api.log');
$wecom_log = tailLog($cache_dir . '/wecom.log');
$qq_log    = tailLog($cache_dir . '/qq.log');
$qqbot_log = tailLog($cache_dir . '/qqbot.log');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>API接入 - Excel数据查询系统</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Microsoft YaHei', 'Segoe UI', Arial, sans-serif; background: #f5f7fa; }
        .container { max-width: 1200px; margin: 0 auto; padding: 20px; }
        header { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 20px; border-radius: 15px; margin-bottom: 20px; }
        header h1 { font-size: 24px; margin-bottom: 15px; display: flex; align-items: center; gap: 10px; }
        nav { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        nav a, nav span { color: white; text-decoration: none; padding: 8px 15px; background: rgba(255,255,255,0.2); border-radius: 20px; font-size: 14px; }
        nav a:hover { background: rgba(255,255,255,0.3); }
        .alert { padding: 15px; border-radius: 8px; margin: 15px 0; display: flex; align-items: center; gap: 10px; }
        .alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-danger { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        .card { background: white; padding: 25px; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.08); margin-bottom: 20px; }
        .card h2 { color: #2c3e50; margin-bottom: 20px; padding-bottom: 10px; border-bottom: 2px solid #f1f3f5; display: flex; align-items: center; gap: 10px; }
        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; color: #2c3e50; font-weight: 600; margin-bottom: 6px; font-size: 14px; }
        .form-group p.hint { color: #666; font-size: 13px; margin-top: 4px; line-height: 1.5; }
        .form-group input[type="text"], .form-group input[type="password"] { width: 100%; padding: 10px 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 14px; font-family: Consolas, monospace; }
        .row { display: flex; gap: 8px; }
        .row input { flex: 1; }
        .btn { display: inline-flex; align-items: center; gap: 8px; padding: 10px 20px; border: none; border-radius: 6px; font-size: 15px; font-weight: 500; cursor: pointer; transition: all 0.3s ease; }
        .btn-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 5px 15px rgba(102,126,234,0.3); }
        .btn-light { background: #eef1f6; color: #2c3e50; padding: 10px 14px; font-size: 14px; white-space: nowrap; }
        .btn-danger { background: #dc3545; color: white; }
        code, pre { font-family: Consolas, monospace; background: #f8f9fa; border-radius: 6px; }
        code { padding: 2px 6px; font-size: 13px; word-break: break-all; }
        pre { padding: 12px; font-size: 13px; overflow-x: auto; line-height: 1.6; margin: 8px 0; }
        .status-ok { color: #28a745; font-weight: 600; }
        .status-no { color: #dc3545; font-weight: 600; }
        .logbox { background: #2c3e50; color: #d6e4f0; padding: 12px; border-radius: 8px; font-family: Consolas, monospace; font-size: 12px; line-height: 1.7; overflow-x: auto; white-space: pre; max-height: 320px; overflow-y: auto; }
        ol.steps { margin-left: 20px; color: #444; font-size: 14px; line-height: 1.9; }
    </style>
</head>
<body>
    <div class="container">
        <header>
            <h1><i class="fas fa-plug"></i> API接入</h1>
            <nav>
                <span>欢迎, <?= escape($admin['username']) ?></span>
                <a href="dashboard.php"><i class="fas fa-home"></i> 面板首页</a>
                <a href="users.php"><i class="fas fa-users"></i> 用户管理</a>
                <a href="upload.php"><i class="fas fa-upload"></i> 上传文件</a>
                <a href="change-password.php"><i class="fas fa-key"></i> 修改密码</a>
                <a href="settings.php"><i class="fas fa-cog"></i> 系统设置</a>
                <a href="api-config.php"><i class="fas fa-plug"></i> API接入</a>
                <a href="../index.php" target="_blank"><i class="fas fa-external-link-alt"></i> 前台查看</a>
                <a href="logout.php"><i class="fas fa-sign-out-alt"></i> 退出登录</a>
            </nav>
        </header>

        <?php if ($message): ?>
        <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= escape($message) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
        <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= escape($error) ?></div>
        <?php endif; ?>

        <div class="card">
            <h2><i class="fas fa-code"></i> API 查询接口</h2>
            <div class="form-group">
                <label>接口地址</label>
                <div class="row">
                    <input type="text" id="queryUrl" readonly value="<?= escape($query_url) ?>">
                    <button type="button" class="btn btn-light" onclick="copyText('queryUrl')"><i class="fas fa-copy"></i> 复制</button>
                </div>
            </div>
            <div class="form-group">
                <label>API 密钥 <?= $api_key_set ? '<span class="status-ok">（已设置）</span>' : '<span class="status-no">（未设置，接口拒绝服务）</span>' ?></label>
                <div class="row">
                    <input type="password" id="apiKey" readonly value="<?= $api_key_set ? '••••••••••••••••' : '' ?>" placeholder="未设置">
                    <button type="button" class="btn btn-light" onclick="toggleKey()"><i class="fas fa-eye"></i> 显示</button>
                    <button type="button" class="btn btn-light" onclick="copyKey()"><i class="fas fa-copy"></i> 复制</button>
                </div>
                <p class="hint">密钥默认掩码，点击「显示」后才从服务器取回。重新生成后旧密钥立即失效，调用方需同步更新。</p>
            </div>
            <form method="POST" onsubmit="return confirm('重新生成后旧密钥立即失效，确定继续？');">
                <input type="hidden" name="csrf_token" value="<?= escape($csrf) ?>">
                <input type="hidden" name="action" value="regen_api_key">
                <button type="submit" class="btn btn-danger"><i class="fas fa-sync-alt"></i> 重新生成密钥</button>
            </form>
            <div class="form-group" style="margin-top:20px;">
                <label>调用格式</label>
                <pre>GET  <?= escape($query_url) ?>?key=API密钥&amp;text=低保 张三
POST <?= escape($query_url) ?>   参数: key=API密钥, text=低保 张三</pre>
                <p class="hint">text 格式为「查询类型 关键词」：在文件名包含查询类型的文件里搜索关键词，返回 JSON
                （success / message / text / data / headers / total），机器人取 text 字段回复即可，单次最多返回 20 条。</p>
            </div>
        </div>

        <div class="card">
            <h2><i class="fab fa-weixin"></i> 企业微信接入
                <?= $wecom_ready ? '<span class="status-ok">（已配置）</span>' : '<span class="status-no">（未配置完整）</span>' ?></h2>
            <div class="form-group">
                <label>回调 URL（填到企微后台「接收消息 → 设置 API 接收」）</label>
                <div class="row">
                    <input type="text" id="wecomUrl" readonly value="<?= escape($wecom_url) ?>">
                    <button type="button" class="btn btn-light" onclick="copyText('wecomUrl')"><i class="fas fa-copy"></i> 复制</button>
                </div>
            </div>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= escape($csrf) ?>">
                <input type="hidden" name="action" value="save_wecom">
                <div class="form-group">
                    <label>企业 ID（CorpID）</label>
                    <input type="text" name="wecom_corp_id" value="<?= escape($wecom_corp) ?>" placeholder="ww...">
                </div>
                <div class="form-group">
                    <label>应用 AgentID</label>
                    <input type="text" name="wecom_agent_id" value="<?= escape($wecom_agent) ?>" placeholder="1000002">
                </div>
                <div class="form-group">
                    <label>应用 Secret <?= $wecom_secret_set ? '（已设置，留空不修改）' : '（未设置）' ?></label>
                    <input type="password" name="wecom_secret" value="" placeholder="<?= $wecom_secret_set ? '••••••••（留空不修改）' : '被动回复可不填' ?>" autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label>Token <?= $wecom_token_set ? '（已设置，留空不修改）' : '（未设置）' ?></label>
                    <div class="row">
                        <input type="text" name="wecom_token" id="wecomToken" value="" placeholder="<?= $wecom_token_set ? '••••••••（留空不修改）' : '与企微后台填相同值' ?>">
                        <button type="button" class="btn btn-light" onclick="genToken()"><i class="fas fa-random"></i> 生成</button>
                    </div>
                </div>
                <div class="form-group">
                    <label>EncodingAESKey <?= $wecom_aes_set ? '（已设置，留空不修改）' : '（未设置）' ?></label>
                    <div class="row">
                        <input type="text" name="wecom_aes_key" id="wecomAesKey" value="" maxlength="43" placeholder="<?= $wecom_aes_set ? '••••••••（留空不修改）' : '43 位字母数字，与企微后台填相同值' ?>">
                        <button type="button" class="btn btn-light" onclick="genAesKey()"><i class="fas fa-random"></i> 生成</button>
                    </div>
                </div>
                <div class="form-group">
                    <label>允许查询的成员 UserID（逗号分隔，留空 = 不限制）</label>
                    <input type="text" name="wecom_allowed_users" value="<?= escape($wecom_allowed) ?>" placeholder="zhangsan,lisi">
                    <p class="hint">名单数据敏感，建议填写白名单，只允许指定成员通过企微查询。</p>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> 保存企微配置</button>
            </form>
            <div class="form-group" style="margin-top:20px;">
                <label>配置顺序</label>
                <ol class="steps">
                    <li>先在本页填好 CorpID / AgentID / Token / EncodingAESKey 并保存（Token、AESKey 可用「生成」按钮）；</li>
                    <li>再去企业微信后台 → 应用管理 → 自建应用 → 接收消息 → 设置 API 接收：URL 填上方回调 URL，Token、EncodingAESKey 填与本站相同的值；</li>
                    <li>企微后台保存时会立即向回调 URL 发 GET 验签，本站先保存好才能通过；</li>
                    <li>在企微应用里发「低保 张三」即可查询。</li>
                </ol>
            </div>
        </div>


        <div class="card">
            <h2><i class="fab fa-qq"></i> QQ扫码机器人（个人号）
                <span id="qqLoginBadge"><?= $qq_state['isLogin'] ? '<span class="status-ok">（已登录 ' . escape($qq_state['uin']) . '）</span>' : '<span class="status-no">（未登录）</span>' ?></span></h2>
            <p class="hint" style="margin-bottom:12px;">桥接服务 tp-qq-bridge：<?= $bridge_ok ? '<span class="status-ok">运行中</span>' : '<span class="status-no">未响应（查服务器 systemd）</span>' ?>。
            用手机 QQ 扫下方二维码登录机器人小号（务必用小号，个人号自动化有风控/冻结风险）。
            登录后私聊发「低保 张三」、群里 @机器人 发同样格式即可查询；非查询格式不回复。</p>
            <div id="qqQrBox" style="text-align:center; margin:16px 0; <?= $qq_state['isLogin'] ? 'display:none;' : '' ?>">
                <div id="qqQr" style="display:inline-block; padding:12px; background:#fff; border:1px solid #eee; border-radius:8px;"></div>
                <p class="hint" id="qqQrHint"><?= $qq_state['reachable'] ? '二维码约 2 分钟过期，过期点刷新' : 'NapCat 未响应，请查服务器容器 tp-napcat 是否运行' ?></p>
                <button type="button" class="btn btn-light" onclick="refreshQr()"><i class="fas fa-sync-alt"></i> 刷新二维码</button>
            </div>
            <p id="qqLoggedInfo" style="<?= $qq_state['isLogin'] ? '' : 'display:none;' ?>">
                已登录：<strong><?= escape($qq_state['nick']) ?></strong>（<?= escape($qq_state['uin']) ?>）</p>
            <form method="POST" style="margin-top:16px;">
                <input type="hidden" name="csrf_token" value="<?= escape($csrf) ?>">
                <input type="hidden" name="action" value="save_qq">
                <div class="form-group">
                    <label>允许查询的 QQ 号（逗号分隔，留空 = 私聊全开）</label>
                    <input type="text" name="qq_allowed_users" value="<?= escape($qq_allowed_users) ?>" placeholder="123456,789012">
                </div>
                <div class="form-group">
                    <label>允许查询的群号（逗号分隔，留空 = 所有群仅 @ 时响应）</label>
                    <input type="text" name="qq_allowed_groups" value="<?= escape($qq_allowed_groups) ?>" placeholder="987654321">
                    <p class="hint">名单数据敏感，建议填写白名单。保存后桥接服务下条消息起生效，无需重启。</p>
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> 保存白名单</button>
            </form>
        </div>

        <div class="card">
            <h2><i class="fab fa-qq"></i> QQ官方机器人（开放平台）
                <?= $qqbot_ready ? '<span class="status-ok">（已配置）</span>' : '<span class="status-no">（未配置完整）</span>' ?></h2>
            <div class="form-group">
                <label>回调地址（填到 QQ 开放平台机器人「开发设置 → 回调地址」）</label>
                <div class="row">
                    <input type="text" id="qqbotUrl" readonly value="<?= escape($qqbot_url) ?>">
                    <button type="button" class="btn btn-light" onclick="copyText('qqbotUrl')"><i class="fas fa-copy"></i> 复制</button>
                </div>
            </div>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= escape($csrf) ?>">
                <input type="hidden" name="action" value="save_qqbot">
                <div class="form-group">
                    <label>AppID</label>
                    <input type="text" name="qqbot_app_id" value="<?= escape($qqbot_app_id) ?>" placeholder="开放平台机器人 AppID">
                </div>
                <div class="form-group">
                    <label>AppSecret <?= $qqbot_secret_set ? '（已设置，留空不修改）' : '（未设置）' ?></label>
                    <input type="password" name="qqbot_secret" value="" placeholder="<?= $qqbot_secret_set ? '••••••••（留空不修改）' : '开放平台机器人 AppSecret' ?>" autocomplete="new-password">
                </div>
                <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> 保存官方机器人配置</button>
            </form>
            <div class="form-group" style="margin-top:20px;">
                <label>配置顺序</label>
                <ol class="steps">
                    <li>在 QQ 开放平台（q.qq.com）创建机器人，拿到 AppID / AppSecret；</li>
                    <li>先在本页填好并保存；</li>
                    <li>再去开放平台 → 机器人 → 开发设置：回调地址填上方 URL，勾选群聊 @ 消息 / 单聊消息事件，保存时平台发验证请求，本站签名校验通过即配置成功；</li>
                    <li>群里 @机器人 或私聊发「低保 张三」即可查询。</li>
                </ol>
            </div>
        </div>

        <div class="card">
            <h2><i class="fas fa-list-alt"></i> 最近调用日志</h2>
            <div class="form-group">
                <label>API 查询（cache/api.log，最近 20 行）</label>
                <div class="logbox"><?= $api_log ? escape(implode("\n", $api_log)) : '暂无记录' ?></div>
            </div>
            <div class="form-group">
                <label>企业微信查询（cache/wecom.log，最近 20 行）</label>
                <div class="logbox"><?= $wecom_log ? escape(implode("\n", $wecom_log)) : '暂无记录' ?></div>
            </div>
            <div class="form-group">
                <label>QQ扫码机器人查询（cache/qq.log，最近 20 行）</label>
                <div class="logbox"><?= $qq_log ? escape(implode("\n", $qq_log)) : '暂无记录' ?></div>
            </div>
            <div class="form-group">
                <label>QQ官方机器人查询（cache/qqbot.log，最近 20 行）</label>
                <div class="logbox"><?= $qqbot_log ? escape(implode("\n", $qqbot_log)) : '暂无记录' ?></div>
            </div>
        </div>
    </div>

    <script>
    var csrfToken = <?= json_encode($csrf) ?>;
    var keyLoaded = false;
    function copyText(id) {
        var el = document.getElementById(id);
        el.select();
        navigator.clipboard.writeText(el.value).then(function(){ alert('已复制'); });
    }
    function fetchKey(cb) {
        if (keyLoaded) { cb(document.getElementById('apiKey').value); return; }
        var fd = new FormData();
        fd.append('action', 'reveal_api_key');
        fd.append('csrf_token', csrfToken);
        fetch('api-config.php', {method: 'POST', body: fd})
            .then(function(r){ return r.json(); })
            .then(function(d){
                document.getElementById('apiKey').value = d.key || '';
                keyLoaded = true;
                cb(d.key || '');
            });
    }
    function toggleKey() {
        var el = document.getElementById('apiKey');
        if (el.type === 'password') {
            fetchKey(function(){ el.type = 'text'; });
        } else {
            el.type = 'password';
        }
    }
    function copyKey() {
        fetchKey(function(k){
            navigator.clipboard.writeText(k).then(function(){ alert('密钥已复制'); });
        });
    }
    function randomStr(len) {
        var chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        var arr = new Uint32Array(len);
        crypto.getRandomValues(arr);
        var s = '';
        for (var i = 0; i < len; i++) s += chars[arr[i] % chars.length];
        return s;
    }
    function genToken() { document.getElementById('wecomToken').value = randomStr(32); }
    function genAesKey() { document.getElementById('wecomAesKey').value = randomStr(43); }
    </script>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script>
    var qqQrObj = null, qqLastQrUrl = '';
    function renderQr(url) {
        if (!url || url === qqLastQrUrl) return;
        qqLastQrUrl = url;
        var box = document.getElementById('qqQr');
        box.innerHTML = '';
        qqQrObj = new QRCode(box, {text: url, width: 220, height: 220});
    }
    function applyQqState(d) {
        if (!d) return;
        if (d.isLogin) {
            document.getElementById('qqQrBox').style.display = 'none';
            var info = document.getElementById('qqLoggedInfo');
            info.style.display = '';
            info.innerHTML = '已登录：<strong></strong>（' + (d.uin || '') + '）';
            info.querySelector('strong').textContent = d.nick || '';
            document.getElementById('qqLoginBadge').innerHTML = '<span class="status-ok">（已登录 ' + (d.uin || '') + '）</span>';
        } else {
            document.getElementById('qqQrBox').style.display = '';
            if (!d.reachable) {
                document.getElementById('qqQrHint').textContent = 'NapCat 未响应，请查服务器容器 tp-napcat 是否运行';
            }
            renderQr(d.qrcodeurl);
        }
    }
    function qqAction(action) {
        var fd = new FormData();
        fd.append('action', action);
        fd.append('csrf_token', csrfToken);
        return fetch('api-config.php', {method: 'POST', body: fd}).then(function(r){ return r.json(); });
    }
    function refreshQr() { qqLastQrUrl = ''; qqAction('qq_refresh_qr').then(applyQqState); }
    applyQqState(<?= json_encode($qq_state, JSON_UNESCAPED_UNICODE) ?>);
    setInterval(function(){ qqAction('qq_status').then(applyQqState).catch(function(){}); }, 3000);
    </script>
</body>
</html>
