<?php
// api/query.php - AI查询接口（供企业微信机器人等接入）
// 用法: GET api/query.php?key=API密钥&text=养老金 张三
// 返回 JSON: {success, message, text, data, total}

error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING & ~E_NOTICE);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/excel-reader.php';


// 调用日志（时间/IP/查询词/条数，不记密钥）
function logApiCall($text, $result) {
    $line = date('Y-m-d H:i:s') . ' ip=' . ($_SERVER['REMOTE_ADDR'] ?? '-')
          . ' text=' . str_replace(["\r","\n"], ' ', (string)$text)
          . ' result=' . $result . "\n";
    @file_put_contents(__DIR__ . '/../cache/api.log', $line, FILE_APPEND);
}

// API 密钥（后台「API接入」页管理）
$API_KEY = defined('API_KEY') ? API_KEY : (getenv('API_KEY') ?: '');

// 验证密钥（未配置或仍为默认占位时拒绝服务）
$key = $_GET['key'] ?? $_POST['key'] ?? '';
if ($API_KEY === '' || $API_KEY === 'changeme' || !hash_equals($API_KEY, (string)$key)) {
    logApiCall($_GET['text'] ?? $_POST['text'] ?? '', 'auth_failed');
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => '密钥无效']);
    exit;
}

// 获取查询文本
$text = trim($_GET['text'] ?? $_POST['text'] ?? '');
if ($text === '') {
    echo json_encode(['success' => false, 'message' => '请输入查询内容，如：养老金 张三']);
    exit;
}

// 解析查询意图：格式为 "查询类型 关键词"
// 例如: "养老金 张三" / "低保 李四" / "防溺水 王五"
$parts = preg_split('/\s+/', $text, 2);
if (count($parts) < 2) {
    echo json_encode(['success' => false, 'message' => '格式错误，请用「查询类型 关键词」，如：养老金 张三']);
    exit;
}

$fileKeyword = $parts[0];
$searchKeyword = trim($parts[1]);

// 查找匹配的文件
$db = new Database();
$files = ExcelReader::getAvailableFiles();

$matchedFile = null;
foreach ($files as $file) {
    if (stripos($file['original_name'], $fileKeyword) !== false) {
        $matchedFile = $file;
        break;
    }
}

if (!$matchedFile) {
    logApiCall($text, 'file_not_found');
    echo json_encode([
        'success' => false,
        'message' => "未找到包含「{$fileKeyword}」的文件，请确认文件名"
    ]);
    exit;
}

if (!file_exists($matchedFile['file_path'])) {
    echo json_encode([
        'success' => false,
        'message' => "文件「{$matchedFile['original_name']}」不存在"
    ]);
    exit;
}

// 搜索数据
try {
    set_time_limit(60);
    $excelReader = new ExcelReader($matchedFile['file_path']);
    $keywords = preg_split('/\s+/', $searchKeyword);
    $searchResults = $excelReader->searchData($keywords);
    
    $data = $searchResults['data'] ?? [];
    $total = count($data);
    
    // 限制返回数量
    $limit = 20;
    $returnData = array_slice($data, 0, $limit);
    
    // 格式化文本输出
    $headers = $searchResults['headers'] ?? [];
    $lines = [];
    $lines[] = "文件：{$matchedFile['original_name']}";
    $lines[] = "查询：{$searchKeyword}";
    $lines[] = "共找到 {$total} 条记录" . ($total > $limit ? "（显示前 {$limit} 条）" : "");
    $lines[] = "";
    
    if ($total > 0) {
        $lines[] = implode(' | ', $headers);
        $lines[] = str_repeat('-', 60);
        foreach ($returnData as $row) {
            $vals = array_values($row);
            $lines[] = implode(' | ', $vals);
        }
    } else {
        $lines[] = "未找到匹配记录";
    }
    
    logApiCall($text, 'total=' . $total);
    echo json_encode([
        'success' => true,
        'message' => "查询完成，共 {$total} 条",
        'text' => implode("\n", $lines),
        'data' => $returnData,
        'headers' => $headers,
        'total' => $total,
        'file' => $matchedFile['original_name']
    ], JSON_UNESCAPED_UNICODE);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => '查询失败: ' . $e->getMessage()
    ]);
}
