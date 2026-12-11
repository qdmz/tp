<?php
// includes/config.sample.php - 配置模板
// 部署时复制为 config.php 并修改数据库信息

// 强制设置编码
@ini_set('default_charset', 'UTF-8');
@ini_set('internal_encoding', 'UTF-8');
@ini_set('output_encoding', 'UTF-8');
@ini_set('input_encoding', 'UTF-8');

// 设置HTTP头
if (!headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
}

// 设置时区
date_default_timezone_set('Asia/Shanghai');

// 错误报告
error_reporting(E_ALL);
ini_set('display_errors', 1);

// 数据库配置（请修改为你的数据库信息）
define('DB_HOST', 'localhost');
define('DB_NAME', 'excel_query');
define('DB_USER', 'root');
define('DB_PASS', '');

// 文件上传配置
define('MAX_FILE_SIZE', 10485760); // 10MB
define('UPLOAD_DIR', dirname(__DIR__) . '/uploads/excel/');
