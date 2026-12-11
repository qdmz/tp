<?php
// edit_user.php - 编辑用户独立页面
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/user-manager.php';

$auth = new Auth();
$admin = $auth->getCurrentAdmin();
if (!$admin) {
    header('Location: login.php');
    exit;
}

$db = new Database();
$userId = intval($_GET['id'] ?? 0);
$user = $db->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
if (!$user) {
    die('用户不存在');
}

$error = '';
$success = '';
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $real_name = trim($_POST['real_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $department = trim($_POST['department'] ?? '');
    $status = intval($_POST['status'] ?? 1);
    $password = $_POST['password'] ?? '';

    try {
        $um = new UserManager();
        $data = ['real_name' => $real_name, 'email' => $email, 'phone' => $phone, 'department' => $department, 'status' => $status];
        if ($password !== '') {
            $data['password'] = password_hash($password, PASSWORD_DEFAULT);
        }
        $um->updateUser($userId, $data);
        $success = '修改成功';
        $user = $db->fetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
    } catch (Exception $e) {
        $error = '修改失败: ' . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>编辑用户 - Excel数据查询系统</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', 'Microsoft YaHei', sans-serif; background: #f0f2f5; padding: 20px; }
        .edit-card {
            background: #fff; border-radius: 10px; padding: 30px; max-width: 600px; margin: 0 auto;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
        }
        .edit-card h2 { font-size: 18px; color: #1f4666; margin-bottom: 24px; }
        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-size: 13px; font-weight: 600; color: #374151; margin-bottom: 5px; }
        .form-group input, .form-group select {
            width: 100%; padding: 9px 12px; border: 1px solid #dde4ec; border-radius: 6px; font-size: 14px;
        }
        .btn {
            padding: 9px 22px; border: 0; border-radius: 6px; cursor: pointer; font-size: 14px; font-weight: 500;
        }
        .btn-primary { background: #2c5f8a; color: #fff; }
        .btn-primary:hover { background: #1f4666; }
        .btn-secondary { background: #e5e7eb; color: #374151; }
        .alert { padding: 11px 14px; border-radius: 8px; margin-bottom: 16px; font-size: 13px; }
        .alert-danger { background: #fef2f2; border: 1px solid #fecaca; color: #dc2626; }
        .alert-success { background: #f0fdf4; border: 1px solid #bbf7d0; color: #16a34a; }
        .actions { display: flex; gap: 10px; margin-top: 22px; }
        .actions .btn { flex: 1; }
    </style>
</head>
<body>
    <div class="edit-card">
        <h2><i class="fas fa-user-edit"></i> 编辑用户</h2>
        <?php if ($error): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
        <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>
        <form method="POST">
            <div class="form-group">
                <label>用户名（不可修改）</label>
                <input type="text" value="<?= htmlspecialchars($user['username']) ?>" disabled>
            </div>
            <div class="form-group">
                <label>真实姓名</label>
                <input type="text" name="real_name" value="<?= htmlspecialchars($user['real_name'] ?: '') ?>">
            </div>
            <div class="form-group">
                <label>邮箱</label>
                <input type="email" name="email" value="<?= htmlspecialchars($user['email'] ?: '') ?>">
            </div>
            <div class="form-group">
                <label>电话</label>
                <input type="text" name="phone" value="<?= htmlspecialchars($user['phone'] ?: '') ?>">
            </div>
            <div class="form-group">
                <label>部门</label>
                <input type="text" name="department" value="<?= htmlspecialchars($user['department'] ?: '') ?>">
            </div>
            <div class="form-group">
                <label>状态</label>
                <select name="status">
                    <option value="1" <?= $user['status'] ? 'selected' : '' ?>>正常</option>
                    <option value="0" <?= $user['status'] ? '' : 'selected' ?>>禁用</option>
                </select>
            </div>
            <div class="form-group">
                <label>重置密码（留空不修改）</label>
                <input type="password" name="password" placeholder="留空则不修改密码">
            </div>
            <div class="actions">
                <button type="submit" class="btn btn-primary">保存修改</button>
                <a href="users.php" class="btn btn-secondary">取消</a>
            </div>
        </form>
    </div>
</body>
</html>
