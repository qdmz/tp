<?php
// api/qqbot.php - QQ 开放平台官方机器人 Webhook 回调
// 开放平台「开发设置 -> 回调地址」填：https://你的域名/api/qqbot.php（须 HTTPS，端口 80/443/8080/8443）
// 配置在 includes/config.php：QQBOT_APP_ID / QQBOT_SECRET（Bot Secret，即 ClientSecret）
// 可选覆盖：QQBOT_TOKEN_URL / QQBOT_API_BASE（默认见下；官方现行统一地址为 https://api.bot.qq.com，
//            旧地址 bots.qq.com / api.sgroup.qq.com 仍可用，如需切换在 config.php 定义这两个常量即可）
// 流程：op=13 回调地址验证（ed25519 签名）；op=0 事件验签 -> 内部查询 -> OpenAPI 被动回复
// 日志：cache/qqbot.log（时间/事件/openid/查询词/条数，不记 secret 与 token）；
//       access_token 缓存 cache/qqbot_token.json（0600）

error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING & ~E_NOTICE);
ini_set('display_errors', '0');
ignore_user_abort(true);
set_time_limit(30);

$configFile = __DIR__ . '/../includes/config.php';
if (is_file($configFile)) {
    require_once $configFile;
}

$QQBOT_APP_ID = defined('QQBOT_APP_ID') ? trim((string)QQBOT_APP_ID) : '';
$QQBOT_SECRET = defined('QQBOT_SECRET') ? trim((string)QQBOT_SECRET) : '';
$QQBOT_TOKEN_URL = defined('QQBOT_TOKEN_URL') && trim((string)QQBOT_TOKEN_URL) !== ''
    ? trim((string)QQBOT_TOKEN_URL)
    : 'https://bots.qq.com/app/getAppAccessToken';
$QQBOT_API_BASE = defined('QQBOT_API_BASE') && trim((string)QQBOT_API_BASE) !== ''
    ? rtrim(trim((string)QQBOT_API_BASE), '/')
    : 'https://api.sgroup.qq.com';

function qqbot_json($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
}

function qqbot_cache_dir() {
    $dir = __DIR__ . '/../cache';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}

// 日志：时间 \t 事件 \t openid \t 查询词/说明 \t 条数或结果（不记 secret/token）
function qqbot_log($event, $openid, $text, $result) {
    $clean = function ($v) {
        return str_replace(["\r", "\n", "\t"], ' ', (string)$v);
    };
    $line = date('Y-m-d H:i:s') . "\t" . $clean($event) . "\t" . $clean($openid)
          . "\t" . $clean($text) . "\t" . $clean($result) . "\n";
    @file_put_contents(qqbot_cache_dir() . '/qqbot.log', $line, FILE_APPEND | LOCK_EX);
}

// 由 Bot Secret 派生 ed25519 密钥对（官方算法：secret 重复拼接至 >=32 字节后截断 32 字节作 seed）
// 返回 [secretKey, publicKey]，失败返回 null
function qqbot_keypair($secret) {
    if (!function_exists('sodium_crypto_sign_seed_keypair') || $secret === '') {
        return null;
    }
    $seed = $secret;
    while (strlen($seed) < SODIUM_CRYPTO_SIGN_SEEDBYTES) {
        $seed = str_repeat($seed, 2);
    }
    $seed = substr($seed, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES);
    try {
        $kp = sodium_crypto_sign_seed_keypair($seed);
        $pair = [sodium_crypto_sign_secretkey($kp), sodium_crypto_sign_publickey($kp)];
    } catch (Throwable $e) {
        $pair = null;
    }
    if (function_exists('sodium_memzero')) {
        try { sodium_memzero($seed); } catch (Throwable $e) {}
    }
    return $pair;
}

// 校验事件签名：X-Signature-Ed25519(hex) 对 timestamp + rawBody 的 ed25519 签名
function qqbot_verify($secret, $timestamp, $signatureHex, $rawBody) {
    if ($timestamp === '' || $signatureHex === '') return false;
    $sig = @hex2bin($signatureHex);
    if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) return false;
    if ((ord($sig[63]) & 224) !== 0) return false; // 官方示例的规范性检查
    $pair = qqbot_keypair($secret);
    if ($pair === null) return false;
    try {
        return sodium_crypto_sign_verify_detached($sig, $timestamp . $rawBody, $pair[1]);
    } catch (Throwable $e) {
        return false;
    }
}

// 通用 JSON POST，返回 [httpCode, 响应数组或 null, 原始响应文本]
function qqbot_http_post_json($url, array $body, array $headers = [], $timeout = 10) {
    $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
    $allHeaders = array_merge(['Content-Type: application/json; charset=utf-8'], $headers);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $allHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            return [0, null, 'curl: ' . $err];
        }
    } else {
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $allHeaders),
            'content' => $payload,
            'timeout' => $timeout,
            'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach (($http_response_header ?? []) as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int)$m[1];
        }
        if ($resp === false) {
            return [0, null, 'stream request failed'];
        }
    }
    $decoded = json_decode($resp, true);
    return [$code, is_array($decoded) ? $decoded : null, (string)$resp];
}

// 取 access_token（缓存 cache/qqbot_token.json，提前 60 秒刷新；$force 时强制重新获取）
function qqbot_access_token($appId, $secret, $tokenUrl, $force = false) {
    $cacheFile = qqbot_cache_dir() . '/qqbot_token.json';
    if (!$force && is_file($cacheFile)) {
        $cached = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($cached)
            && ($cached['app_id'] ?? '') === $appId
            && !empty($cached['access_token'])
            && (int)($cached['expires_at'] ?? 0) - time() > 60) {
            return (string)$cached['access_token'];
        }
    }
    list($code, $data, $raw) = qqbot_http_post_json($tokenUrl, [
        'appId' => $appId,
        'clientSecret' => $secret,
    ], [], 5);
    if ($code !== 200 || empty($data['access_token'])) {
        qqbot_log('token_failed', '-', 'http=' . $code, mb_substr($raw, 0, 200, 'UTF-8'));
        return null;
    }
    $expiresIn = (int)($data['expires_in'] ?? 7200);
    if ($expiresIn <= 0) $expiresIn = 7200;
    $record = json_encode([
        'app_id' => $appId,
        'access_token' => (string)$data['access_token'],
        'expires_at' => time() + $expiresIn,
    ]);
    if (@file_put_contents($cacheFile, $record, LOCK_EX) !== false) {
        @chmod($cacheFile, 0600);
    }
    return (string)$data['access_token'];
}

// 发送文本回复（被动回复带 msg_id）；失败记日志返回 false，不抛异常
// $targetType: group | user | channel | dm
function qqbot_send_text($appId, $secret, $tokenUrl, $apiBase, $targetType, $targetId, $content, $msgId) {
    // 文本防超长截断（约 1500 字）
    if (mb_strlen($content, 'UTF-8') > 1500) {
        $content = mb_substr($content, 0, 1450, 'UTF-8')
                 . "\n…（结果过长已截断，请缩小关键词或登录网页查询）";
    }
    switch ($targetType) {
        case 'group':
            $path = '/v2/groups/' . rawurlencode($targetId) . '/messages';
            $body = ['content' => $content, 'msg_type' => 0, 'msg_seq' => 1];
            break;
        case 'user':
            $path = '/v2/users/' . rawurlencode($targetId) . '/messages';
            $body = ['content' => $content, 'msg_type' => 0, 'msg_seq' => 1];
            break;
        case 'dm': // 频道私信
            $path = '/dms/' . rawurlencode($targetId) . '/messages';
            $body = ['content' => $content];
            break;
        case 'channel':
        default:
            $path = '/channels/' . rawurlencode($targetId) . '/messages';
            $body = ['content' => $content];
            break;
    }
    if ($msgId !== '') {
        $body['msg_id'] = $msgId;
    }

    for ($attempt = 0; $attempt < 2; $attempt++) {
        $token = qqbot_access_token($appId, $secret, $tokenUrl, $attempt > 0);
        if ($token === null) {
            return false; // token_failed 已记日志
        }
        list($code, $data, $raw) = qqbot_http_post_json(
            $apiBase . $path,
            $body,
            ['Authorization: QQBot ' . $token],
            10
        );
        if ($code >= 200 && $code < 300) {
            return true;
        }
        // token 失效（401）时清缓存重取重试一次；其余失败直接记录
        if ($code === 401 && $attempt === 0) {
            continue;
        }
        qqbot_log('send_failed', $targetId, $targetType . ' http=' . $code, mb_substr($raw, 0, 200, 'UTF-8'));
        return false;
    }
    return false;
}

// 内部查询：与 api/query.php / api/wecom.php 相同逻辑，返回 [文本, 条数]
function qqbot_query($text) {
    $parts = preg_split('/\s+/', trim($text), 2);
    if (count($parts) < 2 || trim($parts[1]) === '') {
        return ["使用说明：发送「查询类型 关键词」即可查询\n例如：低保 张三", 0];
    }
    $fileKeyword = $parts[0];
    $searchKeyword = trim($parts[1]);

    try {
        require_once __DIR__ . '/../includes/database.php';
        require_once __DIR__ . '/../includes/excel-reader.php';

        $files = ExcelReader::getAvailableFiles();
        $matchedFile = null;
        foreach ($files as $file) {
            if (stripos($file['original_name'], $fileKeyword) !== false) {
                $matchedFile = $file;
                break;
            }
        }
        if (!$matchedFile) {
            return ["未找到包含「{$fileKeyword}」的文件，请确认查询类型", 0];
        }
        if (!file_exists($matchedFile['file_path'])) {
            return ["文件「{$matchedFile['original_name']}」不存在", 0];
        }

        $excelReader = new ExcelReader($matchedFile['file_path']);
        $keywords = preg_split('/\s+/', $searchKeyword);
        $searchResults = $excelReader->searchData($keywords);
        $data = $searchResults['data'] ?? [];
        $total = count($data);
        $limit = 20;
        $headers = $searchResults['headers'] ?? [];

        $lines = [];
        $lines[] = "文件：{$matchedFile['original_name']}";
        $lines[] = "查询：{$searchKeyword}";
        $lines[] = "共找到 {$total} 条记录" . ($total > $limit ? "（显示前 {$limit} 条）" : "");
        $lines[] = "";
        if ($total > 0) {
            $lines[] = implode(' | ', $headers);
            foreach (array_slice($data, 0, $limit) as $row) {
                $lines[] = implode(' | ', array_values($row));
            }
        } else {
            $lines[] = "未找到匹配记录";
        }
        return [implode("\n", $lines), $total];
    } catch (Throwable $e) {
        qqbot_log('query_failed', '-', $text, $e->getMessage());
        return ['查询失败，请稍后再试', 0];
    }
}

// 去掉 @ 标记（频道 <@!id> / <@id> 等；群聊平台通常已剥离，保留兜底）
function qqbot_clean_content($content) {
    $content = preg_replace('/<@!?\d+>/', ' ', (string)$content);
    $content = preg_replace('/<@[^>]+>/', ' ', $content);
    return trim(preg_replace('/\s+/', ' ', $content));
}

// ---------- 主流程 ----------

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$configured = ($QQBOT_APP_ID !== '' && $QQBOT_SECRET !== '');

if ($method === 'GET') {
    header('Content-Type: text/plain; charset=utf-8');
    echo "QQ 官方机器人 Webhook 回调地址\n"
       . "状态：" . ($configured ? "已配置" : "未配置（请在后台填写 QQBOT_APP_ID / QQBOT_SECRET）") . "\n"
       . "用法：在 QQ 群 @机器人 或私聊发送「查询类型 关键词」，例如：低保 张三\n";
    exit;
}

if ($method !== 'POST') {
    qqbot_json(['error' => 'method not allowed'], 405);
    exit;
}

if (!$configured) {
    qqbot_json(['error' => 'QQ机器人未配置：请先在后台填写 QQBOT_APP_ID / QQBOT_SECRET'], 503);
    exit;
}

if (!function_exists('sodium_crypto_sign_seed_keypair')) {
    qqbot_log('no_sodium', '-', '服务器未启用 sodium 扩展', '503');
    qqbot_json(['error' => '服务器未启用 sodium 扩展，无法验签'], 503);
    exit;
}

// 平台透传的 AppID 与本地配置不一致时直接拒绝（请求头缺失则不拦，靠签名校验）
$headerAppId = trim((string)($_SERVER['HTTP_X_BOT_APPID'] ?? ''));
if ($headerAppId !== '' && !hash_equals($QQBOT_APP_ID, $headerAppId)) {
    qqbot_log('appid_mismatch', '-', 'X-Bot-Appid 与配置不一致', '403');
    qqbot_json(['error' => 'appid mismatch'], 403);
    exit;
}

$rawBody = (string)file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload) || !isset($payload['op'])) {
    qqbot_json(['error' => 'invalid payload'], 400);
    exit;
}
$op = (int)$payload['op'];
$d = (isset($payload['d']) && is_array($payload['d'])) ? $payload['d'] : [];

// op=13：回调地址验证，签名内容 event_ts + plain_token
if ($op === 13) {
    $plainToken = isset($d['plain_token']) ? (string)$d['plain_token'] : '';
    $eventTs = isset($d['event_ts']) ? (string)$d['event_ts'] : '';
    if ($plainToken === '' || $eventTs === '') {
        qqbot_json(['error' => 'missing plain_token/event_ts'], 400);
        exit;
    }
    $pair = qqbot_keypair($QQBOT_SECRET);
    if ($pair === null) {
        qqbot_json(['error' => 'sign key derive failed'], 503);
        exit;
    }
    $signature = sodium_crypto_sign_detached($eventTs . $plainToken, $pair[0]);
    qqbot_log('op13_validation', '-', 'plain_token_len=' . strlen($plainToken), 'ok');
    qqbot_json([
        'plain_token' => $plainToken,
        'signature' => bin2hex($signature),
    ]);
    exit;
}

// op=1：心跳（Webhook 模式一般不会收到，兜底应答）
if ($op === 1) {
    qqbot_json(['op' => 11, 'd' => $payload['s'] ?? null]);
    exit;
}

if ($op !== 0) {
    qqbot_json(['op' => 12, 'd' => 0]);
    exit;
}

// op=0：事件，先验签（timestamp + rawBody），失败 403
$timestamp = trim((string)($_SERVER['HTTP_X_SIGNATURE_TIMESTAMP'] ?? ''));
$signatureHex = trim((string)($_SERVER['HTTP_X_SIGNATURE_ED25519'] ?? ''));
if (!qqbot_verify($QQBOT_SECRET, $timestamp, $signatureHex, $rawBody)) {
    qqbot_log('verify_failed', '-', (string)($payload['t'] ?? ''), '403');
    qqbot_json(['error' => 'signature verify failed'], 403);
    exit;
}

$eventType = (string)($payload['t'] ?? '');
$author = (isset($d['author']) && is_array($d['author'])) ? $d['author'] : [];
$msgId = isset($d['id']) ? (string)$d['id'] : '';
$queryText = qqbot_clean_content($d['content'] ?? '');

$targetType = null;
$targetId = '';
$openid = '';
switch ($eventType) {
    case 'GROUP_AT_MESSAGE_CREATE':
        $targetType = 'group';
        $targetId = (string)($d['group_openid'] ?? '');
        $openid = (string)($author['member_openid'] ?? ($author['id'] ?? ''));
        break;
    case 'C2C_MESSAGE_CREATE':
        $targetType = 'user';
        $targetId = (string)($author['user_openid'] ?? ($author['id'] ?? ''));
        $openid = $targetId;
        break;
    case 'AT_MESSAGE_CREATE':
        $targetType = 'channel';
        $targetId = (string)($d['channel_id'] ?? '');
        $openid = (string)($author['id'] ?? '');
        break;
    case 'DIRECT_MESSAGE_CREATE':
        $targetType = 'dm';
        $targetId = (string)($d['guild_id'] ?? '');
        $openid = (string)($author['id'] ?? '');
        break;
    default:
        // 非消息事件：记录后直接回执，不回复
        qqbot_log($eventType !== '' ? $eventType : 'op0_unknown', '-', '', 'ack_only');
        qqbot_json(['op' => 12, 'd' => 0]);
        exit;
}

if ($targetId === '') {
    qqbot_log($eventType, $openid, $queryText, 'no_target');
    qqbot_json(['op' => 12, 'd' => 0]);
    exit;
}

// 快速响应：平台要求 5 秒内应答。PHP-FPM 下先回 op=12 回执并结束请求，
// 再做查询与回复发送（被动回复窗口 5 分钟，足够）；无 fastcgi_finish_request
// 时同步处理完再回执（Excel 搜索通常 <5s）。
$ackSent = false;
if (function_exists('fastcgi_finish_request')) {
    qqbot_json(['op' => 12, 'd' => 0]);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    fastcgi_finish_request();
    $ackSent = true;
}

list($replyText, $resultCount) = qqbot_query($queryText);
qqbot_log($eventType, $openid, $queryText, 'total=' . $resultCount);

$sent = qqbot_send_text(
    $QQBOT_APP_ID, $QQBOT_SECRET, $QQBOT_TOKEN_URL, $QQBOT_API_BASE,
    $targetType, $targetId, $replyText, $msgId
);
if (!$sent) {
    qqbot_log($eventType . '_reply_failed', $openid, $queryText, 'send_failed');
}

if (!$ackSent) {
    qqbot_json(['op' => 12, 'd' => 0]);
}
