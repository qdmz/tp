<?php
// api/wecom.php - 企业微信自建应用回调中间层
// 企微后台「接收消息」回调 URL 填：https://你的域名/api/wecom.php
// 配置在 includes/config.php：WECOM_CORP_ID / WECOM_AGENT_ID / WECOM_SECRET /
// WECOM_TOKEN / WECOM_ENCODING_AES_KEY（Token 与 EncodingAESKey 须与企微后台一致）
// 可选 WECOM_ALLOWED_USERS：逗号分隔的成员 UserID 白名单，空 = 不限制（名单数据敏感，建议填写）
// 流程：GET 验签解密 echostr；POST 验签解密消息 -> 内部查询 -> 被动回复加密 XML

error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING & ~E_NOTICE);
ini_set('display_errors', '0');

require_once __DIR__ . '/../includes/config.php';

$WECOM_TOKEN = defined('WECOM_TOKEN') ? trim((string)WECOM_TOKEN) : '';
$WECOM_AES_KEY = defined('WECOM_ENCODING_AES_KEY') ? trim((string)WECOM_ENCODING_AES_KEY) : '';
$WECOM_CORP_ID = defined('WECOM_CORP_ID') ? trim((string)WECOM_CORP_ID) : '';

if ($WECOM_TOKEN === '' || $WECOM_AES_KEY === '') {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo '企业微信回调未配置：请在后台「API接入」页填写企业微信配置';
    exit;
}

function wecom_signature($token, $timestamp, $nonce, $encrypt) {
    $arr = [$token, $timestamp, $nonce, $encrypt];
    sort($arr, SORT_STRING);
    return sha1(implode('', $arr));
}

function wecom_aes_key($encodingAesKey) {
    $key = base64_decode($encodingAesKey . '=', true);
    return ($key !== false && strlen($key) === 32) ? $key : null;
}

// PKCS7 填充，块大小 32（企微规范）
function wecom_pkcs7_pad($data) {
    $block = 32;
    $pad = $block - (strlen($data) % $block);
    return $data . str_repeat(chr($pad), $pad);
}

function wecom_pkcs7_unpad($data) {
    $pad = ord(substr($data, -1));
    if ($pad < 1 || $pad > 32) return null;
    return substr($data, 0, -$pad);
}

// 解密：明文 = 16字节随机 + 4字节大端长度 + 消息体 + CorpID
function wecom_decrypt($encrypt, $encodingAesKey, $corpId) {
    $key = wecom_aes_key($encodingAesKey);
    if ($key === null) return null;
    $cipher = base64_decode($encrypt, true);
    if ($cipher === false) return null;
    $plain = openssl_decrypt($cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr($key, 0, 16));
    if ($plain === false) return null;
    $plain = wecom_pkcs7_unpad($plain);
    if ($plain === null || strlen($plain) < 20) return null;
    $msgLen = unpack('N', substr($plain, 16, 4))[1];
    $msg = substr($plain, 20, $msgLen);
    $fromCorpId = substr($plain, 20 + $msgLen);
    $GLOBALS['WECOM_RECEIVE_ID'] = $fromCorpId;
    if ($corpId !== '' && $fromCorpId !== $corpId) return null;
    return $msg;
}

function wecom_encrypt($msg, $encodingAesKey, $corpId) {
    $key = wecom_aes_key($encodingAesKey);
    if ($key === null) return null;
    $plain = random_bytes(16) . pack('N', strlen($msg)) . $msg . $corpId;
    $cipher = openssl_encrypt(wecom_pkcs7_pad($plain), 'aes-256-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr($key, 0, 16));
    return $cipher === false ? null : base64_encode($cipher);
}

function wecom_log($fromUser, $query, $count) {
    $dir = __DIR__ . '/../cache';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $line = date('Y-m-d H:i:s') . "\t" . $fromUser . "\t" . $query . "\t" . $count . "\n";
    @file_put_contents($dir . '/wecom.log', $line, FILE_APPEND | LOCK_EX);
}

// 内部查询：与 api/query.php 相同逻辑，返回 [文本, 条数]
function wecom_query($text) {
    require_once __DIR__ . '/../includes/database.php';
    require_once __DIR__ . '/../includes/excel-reader.php';

    $parts = preg_split('/\s+/', trim($text), 2);
    if (count($parts) < 2) {
        return ["格式：查询类型 关键词\n例如：低保 张三", 0];
    }
    $fileKeyword = $parts[0];
    $searchKeyword = trim($parts[1]);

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
    try {
        set_time_limit(60);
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
    } catch (Exception $e) {
        return ['查询失败，请稍后再试', 0];
    }
}

$msgSignature = $_GET['msg_signature'] ?? '';
$timestamp = $_GET['timestamp'] ?? '';
$nonce = $_GET['nonce'] ?? '';

// GET：回调 URL 验证
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $echoStr = $_GET['echostr'] ?? '';
    if ($echoStr === '' || !hash_equals(wecom_signature($WECOM_TOKEN, $timestamp, $nonce, $echoStr), $msgSignature)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo '签名校验失败';
        exit;
    }
    $msg = wecom_decrypt($echoStr, $WECOM_AES_KEY, $WECOM_CORP_ID);
    if ($msg === null) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo '解密失败';
        exit;
    }
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

// POST：接收消息
$rawBody = file_get_contents('php://input');
$xml = @simplexml_load_string($rawBody, 'SimpleXMLElement', LIBXML_NOCDATA);
$encrypt = ($xml !== false && isset($xml->Encrypt)) ? (string)$xml->Encrypt : '';
if ($encrypt === '') { $j = json_decode($rawBody, true); if (is_array($j)) $encrypt = (string)($j['encrypt'] ?? $j['Encrypt'] ?? ''); }
if ($encrypt === '' || !hash_equals(wecom_signature($WECOM_TOKEN, $timestamp, $nonce, $encrypt), $msgSignature)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '签名校验失败';
    exit;
}
$plainXml = wecom_decrypt($encrypt, $WECOM_AES_KEY, $WECOM_CORP_ID);
if ($plainXml === null) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '解密失败';
    exit;
}
$isJson = false; $responseUrl = ''; $jsonContent = '';
$msgXml = @simplexml_load_string($plainXml, 'SimpleXMLElement', LIBXML_NOCDATA);
if ($msgXml === false) {
    $j = json_decode($plainXml, true);
    if (!is_array($j)) { http_response_code(400); exit; }
    $isJson = true;
    $fromUser = (string)($j['from']['userid'] ?? '');
    $toUser = (string)($j['aibotid'] ?? '');
    $msgType = (string)($j['msgtype'] ?? '');
    $agentId = '';
    $jsonContent = trim((string)($j['text']['content'] ?? ''));
    $responseUrl = (string)($j['response_url'] ?? '');
} else {
    $fromUser = (string)($msgXml->FromUserName ?? '');
    $toUser = (string)($msgXml->ToUserName ?? '');
    $msgType = (string)($msgXml->MsgType ?? '');
    $agentId = (string)($msgXml->AgentID ?? (defined('WECOM_AGENT_ID') ? WECOM_AGENT_ID : ''));
}

$help = "发送「查询类型 关键词」即可查询\n例如：低保 张三";
$replyText = $help;
$queryText = '';
$resultCount = 0;

$allowed = defined('WECOM_ALLOWED_USERS') ? trim((string)WECOM_ALLOWED_USERS) : '';
if ($allowed !== '') {
    $list = array_map('trim', explode(',', $allowed));
    if (!in_array($fromUser, $list, true)) {
        $replyText = '无查询权限，请联系管理员开通';
        wecom_log($fromUser, '(无权限)', 0);
    } elseif ($msgType === 'text') {
        $queryText = $isJson ? $jsonContent : trim((string)($msgXml->Content ?? ''));
        list($replyText, $resultCount) = wecom_query($queryText);
        wecom_log($fromUser, $queryText, $resultCount);
    }
} elseif ($msgType === 'text') {
    $queryText = $isJson ? $jsonContent : trim((string)($msgXml->Content ?? ''));
    list($replyText, $resultCount) = wecom_query($queryText);
    wecom_log($fromUser, $queryText, $resultCount);
}

// 企微文本消息上限 2048 字节，超长截断
if (strlen($replyText) > 1900) {
    $replyText = mb_strcut($replyText, 0, 1850, 'UTF-8') . "\n…（结果过长已截断，请缩小关键词或登录网页查询）";
}

if ($isJson) {
    $replyJson = json_encode(['msgtype' => 'stream', 'stream' => ['id' => bin2hex(random_bytes(8)), 'finish' => true, 'content' => $replyText]], JSON_UNESCAPED_UNICODE);
    $rid = $GLOBALS['WECOM_RECEIVE_ID'] ?? '';
    $enc = wecom_encrypt($replyJson, $WECOM_AES_KEY, $rid);
    $ts = (string)time(); $nc = bin2hex(random_bytes(8));
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['encrypt' => $enc, 'msgsignature' => wecom_signature($WECOM_TOKEN, $ts, $nc, $enc), 'timestamp' => $ts, 'nonce' => $nc]);
    exit;
}
$replyXml = '<xml>'
    . '<ToUserName><![CDATA[' . $fromUser . ']]></ToUserName>'
    . '<FromUserName><![CDATA[' . $toUser . ']]></FromUserName>'
    . '<CreateTime>' . time() . '</CreateTime>'
    . '<MsgType><![CDATA[text]]></MsgType>'
    . '<Content><![CDATA[' . str_replace(']]>', ']] >', $replyText) . ']]></Content>'
    . ($agentId !== '' ? '<AgentID>' . htmlspecialchars($agentId, ENT_XML1) . '</AgentID>' : '')
    . '</xml>';

$replyEncrypt = wecom_encrypt($replyXml, $WECOM_AES_KEY, $WECOM_CORP_ID);
if ($replyEncrypt === null) {
    http_response_code(500);
    exit;
}
$replyTimestamp = (string)time();
$replyNonce = bin2hex(random_bytes(8));
$replySignature = wecom_signature($WECOM_TOKEN, $replyTimestamp, $replyNonce, $replyEncrypt);

header('Content-Type: application/xml; charset=utf-8');
echo '<xml>'
    . '<Encrypt><![CDATA[' . $replyEncrypt . ']]></Encrypt>'
    . '<MsgSignature><![CDATA[' . $replySignature . ']]></MsgSignature>'
    . '<TimeStamp>' . $replyTimestamp . '</TimeStamp>'
    . '<Nonce><![CDATA[' . $replyNonce . ']]></Nonce>'
    . '</xml>';
