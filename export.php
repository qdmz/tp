<?php
// export.php - 导出查询结果为CSV（GET参数，独立脚本）
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING & ~E_NOTICE);
ini_set('display_errors', '0');
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/excel-reader.php';
require_once __DIR__ . '/includes/user-auth.php';
$userAuth = new UserAuth();
if (!$userAuth->isLoggedIn()) { http_response_code(403); die('请先登录'); }

$mode = $_GET['mode'] ?? 'csv';
$fileId = intval($_GET['file_id'] ?? 0);
$keyword = trim($_GET['keyword'] ?? '');

if ($fileId <= 0 || $keyword === '') {
    die('参数缺失');
}

$db = new Database();
$sql = "SELECT * FROM excel_files WHERE id = ?";
$file = $db->fetchOne($sql, [$fileId]);

if (!$file || !file_exists($file['file_path'])) {
    die('文件不存在');
}

try {
    $excelReader = new ExcelReader($file['file_path']);
    $keywords = preg_split('/\s+/', $keyword);
    set_time_limit(300);
    $searchResults = $excelReader->searchData($keywords);
    
    if ($mode === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="search_results.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
        fputcsv($out, $searchResults['headers'], ',', '"', '\\');
        $fixLongNum = function ($v) {
            return (is_string($v) && preg_match('/^\d{12,}$/', $v)) ? "\t" . $v : $v;
        };
        foreach ($searchResults['data'] as $row) {
            fputcsv($out, array_map($fixLongNum, array_values($row)), ',', '"', '\\');
        }
        fclose($out);
        exit;
    }
    if ($mode === 'print') {
        header('Content-Type: text/html; charset=utf-8');
        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>打印数据</title>';
        $html .= '<style>body{font-family:Arial,sans-serif}table{border-collapse:collapse;width:100%}th,td{border:1px solid #ddd;padding:6px;text-align:left;font-size:12px}th{background:#f2f2f2}</style>';
        $html .= '</head><body><h2>' . htmlspecialchars($searchResults['title'] ?? '') . '</h2>';
        $html .= '<table><thead><tr>';
        foreach ($searchResults['headers'] as $h) {
            $html .= '<th>' . htmlspecialchars($h) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($searchResults['data'] as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= '<td>' . htmlspecialchars($cell) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></body></html>';
        echo $html;
        exit;
    }
} catch (Exception $e) {
    die('导出失败: ' . $e->getMessage());
}
die('未知导出模式');
