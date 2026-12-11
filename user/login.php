<?php
// user/login.php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/user-auth.php';

$userAuth = new UserAuth();

// 如果已登录，跳转到首页
if ($userAuth->isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'];
    
    if (empty($username) || empty($password)) {
        $error = '请输入用户名和密码';
    } elseif ($userAuth->login($username, $password)) {
        header('Location: ../index.php');
        exit();
    } else {
        $error = '用户名或密码错误';
    }
}
?>
<?php $title = "用户登录"; $showNav = true; require_once __DIR__ . "/../includes/header.php"; ?>
<div class="auth-page">
    <div class="auth-card">
        <div class="auth-header">
            <h2><i class="fas fa-sign-in-alt"></i> 用户登录</h2>
            <p>Excel数据查询系统</p>
        </div>
        <div class="auth-body">
    <div class="login-container">
        <div class="login-box">
            <div class="login-header">
                <div class="logo">
                    <i class="fas fa-user"></i>
                </div>
                <h1><i class="fas fa-sign-in-alt"></i> 用户登录</h1>
                <p>Excel数据查询系统</p>
            </div>
            
            <div class="login-body">
                <?php if ($error): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?>
                </div>
                <?php endif; ?>
                
                <form method="POST" id="loginForm">
                    <div class="form-group">
                        <label for="username"><i class="fas fa-user"></i> 用户名</label>
                        <input type="text" id="username" name="username" 
                               class="form-control" required 
                               placeholder="请输入用户名"
                               autocomplete="username">
                    </div>
                    
                    <div class="form-group">
                        <label for="password"><i class="fas fa-lock"></i> 密码</label>
                        <div class="input-wrapper">
                            <input type="password" id="password" name="password" 
                                   class="form-control" required 
                                   placeholder="请输入密码"
                                   autocomplete="current-password">
                            <button type="button" class="password-toggle" id="passwordToggle">
                                <i class="fas fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-sign-in-alt"></i> 登录
                    </button>
                    
                    <div class="login-footer">
                        <a href="../index.php">
                            <i class="fas fa-home"></i> 返回首页
                        </a>
                        <span style="margin: 0 10px;">|</span>
                        <a href="register.php">
                            <i class="fas fa-user-plus"></i> 注册账号
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        // 密码显示/隐藏
        const passwordToggle = document.getElementById('passwordToggle');
        const passwordInput = document.getElementById('password');
        
        passwordToggle.addEventListener('click', function() {
            const type = passwordInput.type === 'password' ? 'text' : 'password';
            passwordInput.type = type;
            this.innerHTML = type === 'password' ? '<i class="fas fa-eye"></i>' : '<i class="fas fa-eye-slash"></i>';
        });
        
        // 自动焦点
        document.getElementById('username').focus();
        
        // 表单验证
        document.getElementById('loginForm').addEventListener('submit', function(e) {
            const username = document.getElementById('username').value.trim();
            const password = document.getElementById('password').value;
            
            if (!username || !password) {
                e.preventDefault();
                alert('请输入用户名和密码');
                return;
            }
            
            // 显示加载
            const submitBtn = this.querySelector('button[type="submit"]');
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> 登录中...';
            submitBtn.disabled = true;
        });
    });
    </script>
<?php require_once __DIR__ . "/../includes/footer.php"; ?>