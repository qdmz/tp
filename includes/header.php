<?php
// includes/header.php - 统一页眉组件
// 参数: $title 页面标题, $showNav 是否显示导航菜单
$title = $title ?? 'Excel数据查询系统';
$showNav = $showNav ?? false;
$currentPage = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', 'Microsoft YaHei', Arial, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        /* 统一导航栏 */
        .top-nav {
            background: rgba(255,255,255,0.95);
            backdrop-filter: blur(10px);
            padding: 12px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 2px 12px rgba(0,0,0,0.1);
            position: sticky;
            top: 0;
            z-index: 100;
        }
        .top-nav .brand {
            font-size: 18px;
            font-weight: 700;
            color: #4a3f8a;
            text-decoration: none;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .top-nav .brand i { font-size: 22px; color: #667eea; }
        .top-nav .nav-links {
            display: flex;
            gap: 16px;
            align-items: center;
        }
        .top-nav .nav-links a {
            color: #555;
            text-decoration: none;
            font-size: 14px;
            padding: 6px 14px;
            border-radius: 20px;
            transition: all 0.2s;
        }
        .top-nav .nav-links a:hover {
            background: #667eea;
            color: #fff;
        }
        .top-nav .nav-links a.active {
            background: #667eea;
            color: #fff;
        }
        /* 登录/注册页面容器 */
        .auth-page {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .auth-card {
            background: #fff;
            border-radius: 16px;
            box-shadow: 0 8px 32px rgba(0,0,0,0.15);
            max-width: 420px;
            width: 100%;
            overflow: hidden;
        }
        .auth-card .auth-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: #fff;
            padding: 28px 24px;
            text-align: center;
        }
        .auth-card .auth-header h2 {
            font-size: 22px;
            margin-bottom: 6px;
        }
        .auth-card .auth-header p {
            font-size: 13px;
            opacity: 0.85;
        }
        .auth-card .auth-body {
            padding: 28px 24px;
        }
        .auth-card .form-group {
            margin-bottom: 18px;
        }
        .auth-card .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #374151;
            margin-bottom: 6px;
        }
        .auth-card .form-group input,
        .auth-card .form-group select {
            width: 100%;
            padding: 11px 14px;
            border: 1.5px solid #e5e7eb;
            border-radius: 10px;
            font-size: 15px;
            transition: border-color 0.2s;
        }
        .auth-card .form-group input:focus,
        .auth-card .form-group select:focus {
            outline: none;
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102,126,234,0.15);
        }
        .auth-card .btn {
            width: 100%;
            padding: 12px;
            border: 0;
            border-radius: 10px;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
        }
        .auth-card .btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: #fff;
        }
        .auth-card .btn-primary:hover {
            transform: translateY(-1px);
            box-shadow: 0 4px 16px rgba(102,126,234,0.4);
        }
        .auth-card .btn-secondary {
            background: #f3f4f6;
            color: #374151;
        }
        .auth-card .btn-secondary:hover {
            background: #e5e7eb;
        }
        .auth-card .alert {
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 16px;
            font-size: 13px;
        }
        .auth-card .alert-danger {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #dc2626;
        }
        .auth-card .alert-success {
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            color: #16a34a;
        }
        .auth-card .auth-footer {
            text-align: center;
            padding: 16px 24px 24px;
            font-size: 13px;
        }
        .auth-card .auth-footer a {
            color: #667eea;
            text-decoration: none;
            font-weight: 500;
        }
        .auth-card .auth-footer a:hover {
            text-decoration: underline;
        }
        .auth-card .auth-divider {
            text-align: center;
            color: #9ca3af;
            font-size: 12px;
            margin: 16px 0;
            position: relative;
        }
        .auth-card .auth-divider::before,
        .auth-card .auth-divider::after {
            content: '';
            position: absolute;
            top: 50%;
            width: 40%;
            height: 1px;
            background: #e5e7eb;
        }
        .auth-card .auth-divider::before { left: 0; }
        .auth-card .auth-divider::after { right: 0; }
        @media (max-width: 480px) {
            .top-nav { padding: 10px 16px; }
            .top-nav .brand { font-size: 16px; }
            .top-nav .nav-links a { padding: 4px 10px; font-size: 13px; }
            .auth-card { max-width: 100%; }
        }
    </style>
</head>
<body class="unify-fix">
<?php if ($showNav): ?>
<nav class="top-nav">
    <a href="index.php" class="brand"><i class="fas fa-file-excel"></i> <?= htmlspecialchars($title) ?></a>
    <div class="nav-links">
        <a href="index.php" <?= $currentPage == 'index.php' ? 'class="active"' : '' ?>>查询</a>
        <a href="user/login.php" <?= $currentPage == 'login.php' ? 'class="active"' : '' ?>>登录</a>
        <a href="user/register.php" <?= $currentPage == 'register.php' ? 'class="active"' : '' ?>>注册</a>
        <a href="admin/login.php" <?= $currentPage == 'login.php' && strpos($_SERVER['REQUEST_URI'], 'admin') !== false ? 'class="active"' : '' ?>>管理端</a>
    </div>
</nav>
<?php endif; ?>
