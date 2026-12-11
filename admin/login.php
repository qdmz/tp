<?php
// admin/login.php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/auth.php';

$auth = new Auth();

// 如果已登录，跳转到管理面板
if ($auth->isLoggedIn()) {
    header('Location: dashboard.php');
    exit();
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'];
    
    if ($auth->login($username, $password)) {
        header('Location: dashboard.php');
        exit();
    } else {
        $error = '用户名或密码错误';
    }
}
?>
<?php $title = "管理员登录"; $showNav = false; require_once __DIR__ . "/../includes/header.php"; ?>
<div class="auth-page">
    <div class="auth-card">
        <div class="auth-header">
            <h2><i class="fas fa-user-shield"></i> 管理员登录</h2>
            <p>Excel数据查询系统 - 管理端</p>
        </div>
        <div class="auth-body">
    <div class="login-wrapper">
        <div class="login-container">
            <div class="login-box">
                <div class="login-header">
                    <div class="logo">
                        <div class="logo-icon">
                            <i class="fas fa-user-lock"></i>
                        </div>
                        <h1><i class="fas fa-user-cog"></i> 管理员登录</h1>
                        <p>Excel数据查询系统后台管理</p>
                    </div>
                </div>
                
                <div class="login-body">
                    <?php if ($error): ?>
                    <div class="alert alert-danger">
                        <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <?php endif; ?>
                    
                    <form method="POST" class="login-form" id="loginForm">
                        <div class="form-group">
                            <label for="username"><i class="fas fa-user-circle"></i> 用户名</label>
                            <input type="text" id="username" name="username" 
                                   class="form-control" required 
                                   placeholder="请输入管理员用户名"
                                   autocomplete="username">
                            <i class="fas fa-user input-icon"></i>
                        </div>
                        
                        <div class="form-group">
                            <label for="password"><i class="fas fa-key"></i> 密码</label>
                            <input type="password" id="password" name="password" 
                                   class="form-control" required 
                                   placeholder="请输入密码"
                                   autocomplete="current-password">
                            <i class="fas fa-lock input-icon"></i>
                            <button type="button" class="password-toggle" id="passwordToggle">
                                <i class="fas fa-eye"></i>
                            </button>
                        </div>
                        
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-sign-in-alt"></i> 登录系统
                        </button>
                        
                        <div class="login-footer">
                            <a href="../index.php">
                                <i class="fas fa-arrow-left"></i> 返回首页
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    
    <script>
    // 自动焦点到用户名输入框
    document.addEventListener('DOMContentLoaded', function() {
        const usernameInput = document.getElementById('username');
        if (usernameInput) {
            setTimeout(() => {
                usernameInput.focus();
            }, 300);
        }
        
        // 密码显示/隐藏切换
        const passwordToggle = document.getElementById('passwordToggle');
        const passwordInput = document.getElementById('password');
        
        if (passwordToggle && passwordInput) {
            passwordToggle.addEventListener('click', function() {
                const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
                passwordInput.setAttribute('type', type);
                this.innerHTML = type === 'password' ? '<i class="fas fa-eye"></i>' : '<i class="fas fa-eye-slash"></i>';
            });
        }
        
        // 表单验证
        const loginForm = document.getElementById('loginForm');
        if (loginForm) {
            loginForm.addEventListener('submit', function(e) {
                const username = document.getElementById('username').value.trim();
                const password = document.getElementById('password').value;
                
                if (!username) {
                    e.preventDefault();
                    showError('请输入用户名');
                    return;
                }
                
                if (!password) {
                    e.preventDefault();
                    showError('请输入密码');
                    return;
                }
                
                // 显示加载状态
                const submitBtn = this.querySelector('button[type="submit"]');
                submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> 登录中...';
                submitBtn.disabled = true;
            });
        }
        
        // 显示错误提示
        function showError(message) {
            // 如果已有错误提示，先移除
            const existingAlert = document.querySelector('.alert');
            if (existingAlert) {
                existingAlert.remove();
            }
            
            const alertDiv = document.createElement('div');
            alertDiv.className = 'alert alert-danger';
            alertDiv.innerHTML = `<i class="fas fa-exclamation-circle"></i> ${message}`;
            
            const loginBody = document.querySelector('.login-body');
            if (loginBody) {
                const form = loginBody.querySelector('form');
                if (form) {
                    loginBody.insertBefore(alertDiv, form);
                } else {
                    loginBody.prepend(alertDiv);
                }
            }
            
            // 自动消失
            setTimeout(() => {
                if (alertDiv.parentNode) {
                    alertDiv.style.opacity = '0';
                    alertDiv.style.transform = 'translateY(-20px)';
                    setTimeout(() => {
                        if (alertDiv.parentNode) {
                            alertDiv.remove();
                        }
                    }, 300);
                }
            }, 5000);
        }
    });
    
    // 回车键提交表单
    document.addEventListener('keypress', function(e) {
        if (e.key === 'Enter') {
            const activeElement = document.activeElement;
            if (activeElement.tagName === 'INPUT' && activeElement.type !== 'submit') {
                e.preventDefault();
                const submitBtn = document.querySelector('button[type="submit"]');
                if (submitBtn) {
                    submitBtn.click();
                }
            }
        }
    });
    
    // 输入框输入效果
    const inputs = document.querySelectorAll('.form-control');
    inputs.forEach(input => {
        // 输入时添加动画效果
        input.addEventListener('input', function() {
            if (this.value) {
                this.style.borderColor = '#6a11cb';
            } else {
                this.style.borderColor = '#e8f0fe';
            }
        });
        
        // 聚焦效果
        input.addEventListener('focus', function() {
            this.parentElement.style.transform = 'translateY(-2px)';
        });
        
        input.addEventListener('blur', function() {
            this.parentElement.style.transform = 'translateY(0)';
        });
    });
    </script>
<?php require_once __DIR__ . "/../includes/footer.php"; ?>