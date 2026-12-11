<?php
// download.php - 文件下载（需管理员登录）
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/auth.php';

$auth = new Auth();
if (!$auth->isLoggedIn()) {
    header('Location: login.php');
    exit;
}

$fileId = intval($_GET['file_id'] ?? 0);
if ($fileId <= 0) {
    die('无效的文件ID');
}

$db = new Database();
$file = $db->fetchOne("SELECT * FROM excel_files WHERE id = ?", [$fileId]);

if (!$file) {
    die('文件不存在（ID=' . $fileId . '）');
}
if (!file_exists($file['file_path'])) {
    die('文件路径不存在: ' . $file['file_path']);
}

// 安全：路径必须在 uploads 目录内（open_basedir 限制时放宽检查）
$uploadDir = dirname(__DIR__) . '/uploads/excel/';
$realPath = @realpath($file['file_path']);
$uploadReal = @realpath($uploadDir);
if ($realPath === false) {
    // realpath 失败（open_basedir），直接用原路径
    $realPath = $file['file_path'];
}
if ($uploadReal !== false && strpos($realPath, $uploadReal) !== 0) {
    die('非法文件路径');
}

// 输出文件
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . basename($file['original_name']) . '"');
header('Content-Length: ' . filesize($realPath));
header('Cache-Control: no-cache, must-revalidate');
readfile($realPath);
exit;
?>
