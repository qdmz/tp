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

// AI 查询 API 密钥（api/query.php 使用；请改成随机强密钥，未配置或为 changeme 时接口拒绝服务）
define('API_KEY', '');

// 企业微信自建应用回调（api/wecom.php 使用；Token / EncodingAESKey 须与企微后台「接收消息」设置一致）
// 未填写时回调接口返回 503 提示，不影响网页与 API 查询
define('WECOM_CORP_ID', '');          // 企业 ID（企微后台「我的企业」查看）
define('WECOM_AGENT_ID', '');         // 自建应用 AgentId
define('WECOM_SECRET', '');           // 自建应用 Secret（主动发消息时用，被动回复可不填）
define('WECOM_TOKEN', '');            // 回调 Token（企微后台生成/自填，两边一致）
define('WECOM_ENCODING_AES_KEY', ''); // 回调 EncodingAESKey（43 位，两边一致）
// 可选：允许查询的成员 UserID 白名单，逗号分隔；空 = 不限制。名单数据敏感，建议填写
define('WECOM_ALLOWED_USERS', '');

// QQ扫码机器人（个人号，NapCat + tools/qq-bridge 桥接服务使用）
// 允许查询的 QQ 号 / 群号白名单，逗号分隔；空 = 私聊全开、群聊仅 @ 时响应。名单数据敏感，建议填写
define('QQ_ALLOWED_USERS', '');
define('QQ_ALLOWED_GROUPS', '');
// NapCat WebUI（仅本机回环，后台「API接入」页取登录二维码/状态用；token 与 NapCat webui.json 一致）
define('NAPCAT_WEBUI_URL', 'http://127.0.0.1:6099');
define('NAPCAT_WEBUI_TOKEN', '');

// QQ 开放平台官方机器人（api/qqbot.php 使用；q.qq.com 创建机器人后填 AppID / AppSecret）
// 未填写时回调接口返回 503 提示，不影响其它通道
define('QQBOT_APP_ID', '');
define('QQBOT_SECRET', '');
