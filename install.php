<?php
// install.php - Excel数据查询系统 在线安装程序
// 用法：浏览器访问 http://域名/install.php
//   1. 自动检测环境  2. 填写数据库信息并测试连接
//   3. 一键建表+初始数据（幂等，可重复执行）  4. 自动写入 includes/config.php
// 安全提示：安装完成后请删除本文件！

error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);
ini_set('display_errors', '1');
date_default_timezone_set('Asia/Shanghai');
header('Content-Type: text/html; charset=utf-8');

define('ROOT', __DIR__);
define('LOCK_FILE', ROOT . '/.install.lock');
define('CONFIG_FILE', ROOT . '/includes/config.php');

// ---------- 已安装则提示（需重装密码解锁） ----------
$reinstall_pass = $_POST['reinstall_pass'] ?? '';
if (file_exists(CONFIG_FILE) && file_exists(LOCK_FILE)) {
    $stored_pass = trim(file_get_contents(LOCK_FILE));
    if ($reinstall_pass !== '' && $reinstall_pass === $stored_pass) {
        unlink(LOCK_FILE); // 密码正确，删除锁文件，允许重新安装
    } else {
        show_page('alread', null);
        exit;
    }
}

$step = $_POST['step'] ?? '1';
$db_host = trim($_POST['db_host'] ?? '');
$db_name = trim($_POST['db_name'] ?? '');
$db_user = trim($_POST['db_user'] ?? '');
$db_pass = $_POST['db_pass'] ?? '';
$admin_user = trim($_POST['admin_user'] ?? 'admin');
$admin_pass = $_POST['admin_pass'] ?? 'admin123';
$test_users = isset($_POST['test_users']) ? (int)$_POST['test_users'] : 1;

// ---------- 环境检测 ----------
function env_check() {
    $items = [];
    $ok_all = true;

    // PHP 版本
    $ver_ok = version_compare(PHP_VERSION, '7.4.0', '>=');
    $items[] = ['PHP 版本 >= 7.4（推荐 8.x）', PHP_VERSION, $ver_ok];
    $ok_all = $ok_all && $ver_ok;

    // 必需扩展
    foreach (['pdo_mysql' => 'PDO MySQL 扩展', 'zip' => 'zip 扩展(读写xlsx)', 'mbstring' => 'mbstring 扩展', 'fileinfo' => 'fileinfo 扩展', 'session' => 'session 扩展'] as $ext => $label) {
        $ok = extension_loaded($ext);
        $items[] = [$label, $ok ? '已加载' : '未加载', $ok];
        $ok_all = $ok_all && $ok;
    }

    // 必需函数
    foreach (['password_hash' => 'password_hash()', 'move_uploaded_file' => 'move_uploaded_file()', 'mkdir' => 'mkdir()'] as $fn => $label) {
        $ok = function_exists($fn);
        $items[] = [$label, $ok ? '可用' : '不可用', $ok];
        $ok_all = $ok_all && $ok;
    }

    // 上传限制
    $maxup = ini_get('upload_max_filesize');
    $items[] = ['upload_max_filesize（建议 >= 10M）', $maxup, true];

    return [$items, $ok_all];
}

// ---------- 数据库连接测试 ----------
function db_test($host, $name, $user, $pass) {
    try {
        $pdo = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $ver = $pdo->query('SELECT VERSION()')->fetchColumn();
        return ['ok' => true, 'pdo' => $pdo, 'version' => $ver];
    } catch (PDOException $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

// ---------- 建表 + 初始数据（幂等） ----------
function run_install($pdo, $admin_user, $admin_pass, $test_users) {
    $sqls = [
        "CREATE TABLE IF NOT EXISTS admins (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            password VARCHAR(255) NOT NULL,
            real_name VARCHAR(100),
            email VARCHAR(100),
            phone VARCHAR(20),
            role VARCHAR(50) DEFAULT 'admin',
            status TINYINT DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            last_login TIMESTAMP NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) NOT NULL UNIQUE,
            password VARCHAR(255) NOT NULL,
            real_name VARCHAR(100),
            email VARCHAR(100),
            phone VARCHAR(20),
            department VARCHAR(100),
            status TINYINT DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            last_login TIMESTAMP NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS excel_files (
            id INT AUTO_INCREMENT PRIMARY KEY,
            original_name VARCHAR(255) NOT NULL,
            file_path VARCHAR(255) NOT NULL,
            file_size BIGINT NOT NULL,
            file_type VARCHAR(50),
            uploader_id INT NOT NULL,
            upload_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            status TINYINT DEFAULT 1,
            description TEXT,
            FOREIGN KEY (uploader_id) REFERENCES admins(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS system_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT,
            action VARCHAR(100) NOT NULL,
            description TEXT,
            ip_address VARCHAR(50),
            user_agent TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    $done = [];
    foreach ($sqls as $sql) {
        $pdo->exec($sql);
        $done[] = '表就绪: ' . preg_replace('/\s+/', ' ', substr($sql, 0, 40)) . '...';
    }

    // 索引（幂等：先查 information_schema，兼容 MySQL 8，不支持 CREATE INDEX IF NOT EXISTS）
    $indexes = [
        ['idx_admins_username', 'admins', 'username'],
        ['idx_users_username', 'users', 'username'],
        ['idx_excel_files_uploader', 'excel_files', 'uploader_id'],
    ];
    foreach ($indexes as [$idx, $table, $col]) {
        $chk = $pdo->prepare("SELECT 1 FROM information_schema.statistics
                             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?");
        $chk->execute([$table, $idx]);
        if ($chk->fetchColumn() === false) {
            $pdo->exec("CREATE INDEX {$idx} ON {$table}({$col})");
            $done[] = "索引创建: {$idx}";
        }
    }

    // 初始管理员（幂等：同名不重复插入）
    $hash = password_hash($admin_pass, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT IGNORE INTO admins (username, password, real_name, email, role, status)
                          VALUES (?, ?, '系统管理员', 'admin@example.com', 'superadmin', 1)");
    $stmt->execute([$admin_user, $hash]);
    $done[] = "管理员账号: {$admin_user}（初始密码已设置）";

    // 初始测试用户
    if ($test_users >= 1) {
        $h = password_hash('user123', PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT IGNORE INTO users (username, password, real_name, email, department, status) VALUES (?, ?, '测试用户1', 'user1@example.com', '技术部', 1)");
        $stmt->execute(['user1', $h]);
        $done[] = '测试用户: user1 / user123';
    }
    if ($test_users >= 2) {
        $h = password_hash('user123', PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT IGNORE INTO users (username, password, real_name, email, department, status) VALUES (?, ?, '测试用户2', 'user2@example.com', '市场部', 1)");
        $stmt->execute(['user2', $h]);
        $done[] = '测试用户: user2 / user123';
    }
    return $done;
}

// ---------- 写入 config.php（只替换数据库4行，其余保留） ----------
function write_config($host, $name, $user, $pass) {
    if (!file_exists(CONFIG_FILE)) {
        return ['ok' => false, 'error' => '找不到 includes/config.php，请先上传完整源码'];
    }
    $src = file_get_contents(CONFIG_FILE);
    $patterns = [
        "/define\('DB_HOST', '[^']*'\);/" => "define('DB_HOST', '" . addslashes($host) . "');",
        "/define\('DB_NAME', '[^']*'\);/" => "define('DB_NAME', '" . addslashes($name) . "');",
        "/define\('DB_USER', '[^']*'\);/" => "define('DB_USER', '" . addslashes($user) . "');",
        "/define\('DB_PASS', '[^']*'\);/" => "define('DB_PASS', '" . addslashes($pass) . "');",
    ];
    $out = preg_replace(array_keys($patterns), array_values($patterns), $src);
    if ($out === $src) {
        return ['ok' => false, 'error' => 'config.php 中未找到数据库配置行，格式可能不匹配'];
    }
    if (file_put_contents(CONFIG_FILE, $out) === false) {
        return ['ok' => false, 'error' => 'config.php 写入失败，请检查目录权限（建议 755）'];
    }
    return ['ok' => true];
}

// ---------- 页面渲染 ----------
function show_page($mode, $data) {
    [$items, $env_ok] = env_check();
    $ok = $GLOBALS['pdo_ok'] ?? false;
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Excel数据查询系统 - 在线安装</title>
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:'Microsoft YaHei',Arial,sans-serif}
body{background:linear-gradient(135deg,#6a11cb 0%,#2575fc 100%);min-height:100vh;padding:30px 15px}
.card{max-width:680px;margin:0 auto;background:#fff;border-radius:14px;box-shadow:0 20px 60px rgba(0,0,0,.25);overflow:hidden}
.card-head{background:#1e3a8a;color:#fff;padding:22px 28px}
.card-head h1{font-size:20px;font-weight:600}
.card-head p{font-size:13px;opacity:.85;margin-top:6px}
.card-body{padding:26px 28px}
h2{font-size:16px;color:#1e3a8a;margin:22px 0 12px;border-left:4px solid #2563eb;padding-left:10px}
h2:first-child{margin-top:0}
table{width:100%;border-collapse:collapse;font-size:14px;margin-bottom:8px}
td,th{padding:9px 12px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:top}
th{background:#f3f4f6;color:#374151;font-weight:600;width:38%}
.pass{color:#059669;font-weight:600}.fail{color:#dc2626;font-weight:600}
label{display:block;font-size:14px;color:#374151;margin:14px 0 6px;font-weight:600}
input[type=text],input[type=password]{width:100%;padding:10px 12px;border:1px solid #d1d5db;border-radius:8px;font-size:14px}
input[type=text]:focus,input[type=password]:focus{outline:2px solid #93c5fd;border-color:#2563eb}
.row{display:flex;gap:14px}.row>div{flex:1}
.chk{display:flex;align-items:center;gap:8px;font-size:14px;color:#374151;margin:14px 0}
.chk input{width:18px;height:18px}
button{background:linear-gradient(135deg,#2563eb,#1e40af);color:#fff;border:0;border-radius:8px;padding:12px 26px;font-size:15px;cursor:pointer;margin-top:16px}
button:hover{opacity:.9}
button.gray{background:#6b7280}
.note{background:#fef3c7;border:1px solid #fcd34d;color:#92400e;border-radius:8px;padding:12px 14px;font-size:13px;margin-top:18px}
.ok{background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;border-radius:8px;padding:12px 14px;font-size:13px;margin-top:10px}
pre{background:#111827;color:#d1d5db;padding:14px;border-radius:8px;font-size:13px;overflow:auto;margin-top:8px}
.err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;border-radius:8px;padding:12px 14px;font-size:14px;margin-top:14px}
a{color:#2563eb;text-decoration:none}
</style>
</head>
<body>
<div class="card">
<div class="card-head">
<h1>Excel数据查询系统 · 在线安装</h1>
<p>环境检测 → 数据库配置 → 一键安装（PHP 8.x 兼容版）</p>
</div>
<div class="card-body">

<?php if ($mode === 'alread') { ?>
<div class="err">系统已安装过（检测到安装锁文件）。</div>
<h2>重新安装</h2>
<p style="font-size:14px;color:#374151;margin-bottom:14px">请输入管理员密码以解锁重新安装（安装为幂等操作，不会破坏已有数据）：</p>
<form method="post">
<input type="hidden" name="step" value="1">
<label>管理员密码</label>
<input type="password" name="reinstall_pass" required placeholder="输入管理员密码解锁">
<button type="submit">解锁并重新安装</button>
</form>
<div class="note">也可直接删除站点根目录下的 <b>.install.lock</b> 文件后刷新本页。</div>
<p style="margin-top:16px"><a href="index.php">前往首页 →</a> &nbsp; <a href="admin/login.php">管理后台登录 →</a></p>
<?php } elseif ($mode === 'success') { ?>
<div class="ok"><b>✓ 安装成功！</b></div>
<h2>安装结果</h2>
<table>
<tr><th>数据库</th><td><?= htmlspecialchars($data['db_name']) ?> @ <?= htmlspecialchars($data['db_host']) ?></td></tr>
<tr><th>管理员账号</th><td><b><?= htmlspecialchars($data['admin_user']) ?></b> / <?= htmlspecialchars($data['admin_pass']) ?></td></tr>
<tr><th>测试用户</th><td>user1 / user123、user2 / user123</td></tr>
<tr><th>系统状态</th><td>✓ 已安装（安装锁已创建）</td></tr>
</table>
<h2>执行记录</h2>
<pre><?= htmlspecialchars(implode("\n", $data['log'])) ?></pre>
<h2>默认账号</h2>
<table>
<tr><th>管理后台</th><td><b><?= htmlspecialchars($data['admin_user']) ?></b> / <?= htmlspecialchars($data['admin_pass']) ?></td></tr>
<tr><th>用户端（查询页）</th><td>user1 / user123、user2 / user123</td></tr>
</table>
<div class="note"><b>安全提醒：请立即删除本文件 install.php！</b>安装程序保留在线上存在安全风险。删除后系统可正常运行。</div>
<p style="margin-top:16px"><a href="index.php">前往首页 →</a> &nbsp; <a href="admin/login.php">管理后台登录 →</a></p>
<?php } else { ?>

<h2>1. 环境检测</h2>
<table>
<tr><th>检测项</th><th>结果</th><th>状态</th></tr>
<?php foreach ($items as $it) { ?>
<tr><td><?= htmlspecialchars($it[0]) ?></td><td><?= htmlspecialchars((string)$it[1]) ?></td>
<td class="<?= $it[2] ? 'pass' : 'fail' ?>"><?= $it[2] ? '✓ 通过' : '✗ 不通过' ?></td></tr>
<?php } ?>
</table>
<?php if (!$env_ok) { ?>
<div class="err">环境检测未全部通过，请先解决上述 ✗ 项再继续（虚拟空间可在控制面板开启对应扩展）。</div>
<?php } else { ?>

<h2>2. 数据库配置</h2>
<form method="post">
<input type="hidden" name="step" value="2">
<div class="row">
<div><label>数据库主机 (DB_HOST)</label><input type="text" name="db_host" required placeholder="例如 localhost 或 sql309.freehosting.digitalplat.org"></div>
<div><label>数据库名 (DB_NAME)</label><input type="text" name="db_name" required placeholder="例如 alalr_42910869_cha"></div>
</div>
<div class="row">
<div><label>数据库用户名 (DB_USER)</label><input type="text" name="db_user" required placeholder="例如 alalr_42910869"></div>
<div><label>数据库密码 (DB_PASS)</label><input type="password" name="db_pass" required placeholder="数据库密码"></div>
</div>
<label>初始管理员账号</label>
<input type="text" name="admin_user" value="<?= htmlspecialchars($admin_user) ?>" placeholder="admin">
<label>初始管理员密码（至少6位）</label>
<input type="password" name="admin_pass" value="<?= htmlspecialchars($admin_pass) ?>" minlength="6" required>
<label class="chk"><input type="checkbox" name="test_users" value="2" <?= $test_users >= 2 ? 'checked' : '' ?>>同时创建测试用户 user1/user123、user2/user123（可在查询页测试）</label>
<button type="submit">测试连接并安装</button>
</form>

<?php if ($step === '2') { ?>
<?php if (!$ok) { ?>
<div class="err">连接失败：<?= htmlspecialchars($GLOBALS['db_err'] ?? '请检查数据库信息') ?></div>
<?php } else { ?>
<div class="ok">✓ 数据库连接成功（MySQL <?= htmlspecialchars($GLOBALS['db_ver'] ?? '') ?>）</div>
<?php } ?>
<?php } ?>

<?php } ?>
<div class="note">提示：数据库需先在主机控制面板创建（如 digitalplat 免费空间在「数据库」页创建库和账号）。安装为幂等操作，重复执行不会破坏已有数据。</div>

<?php } ?>
</div>
</div>
</body>
</html>
<?php
}

// ---------- 主流程 ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === '2') {
    if (!env_check()[1]) {
        show_page('env_fail', null);
        exit;
    }
    $t = db_test($db_host, $db_name, $db_user, $db_pass);
    if (!$t['ok']) {
        $GLOBALS['db_err'] = $t['error'];
        show_page('form', null);
        exit;
    }
    $GLOBALS['db_ver'] = $t['version'];
    try {
        $log = run_install($t['pdo'], $admin_user, $admin_pass, $test_users);
    } catch (Exception $e) {
        $GLOBALS['db_err'] = '建表失败: ' . $e->getMessage();
        show_page('form', null);
        exit;
    }
    $w = write_config($db_host, $db_name, $db_user, $db_pass);
    if (!$w['ok']) {
        $GLOBALS['db_err'] = $w['error'];
        show_page('form', null);
        exit;
    }
    $log[] = 'config.php 数据库配置已写入';
    file_put_contents(LOCK_FILE, $admin_pass); // 存储重装密码（与管理员密码相同）
    show_page('success', ['log' => $log, 'admin_user' => $admin_user, 'admin_pass' => $admin_pass]);
    exit;
}

show_page('form', null);
