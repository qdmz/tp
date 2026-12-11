# Excel 数据查询系统

基于 PHP + MySQL 的 Excel 文件在线查询系统，支持多文件管理、关键词搜索、分页浏览、CSV 下载和打印。

## 功能

- **多 Excel 文件管理**：管理员上传 .xls/.xlsx 文件，普通用户按文件搜索
- **关键词搜索**：支持多关键词空格分隔，跨列匹配
- **分页浏览**：每页 50 条，AJAX 无刷新翻页
- **CSV 下载**：UTF-8 BOM 编码，Excel 直接打开不乱码；长数字（身份证/电话）加 `\t` 前缀防科学计数法
- **打印**：完整 HTML 表格，自动弹出打印预览
- **用户管理**：管理员可创建/编辑/禁用/删除用户
- **双端登录**：管理端（admin/）+ 用户端（user/）

## 环境要求

- PHP 8.3+（兼容 8.4）
- MySQL 5.7+ / MariaDB 10.3+
- 扩展：pdo_mysql、mbstring、zip、gd

## 部署步骤

### 1. 上传代码

将项目文件上传到 Web 服务器根目录。

### 2. 配置数据库

复制配置模板并修改：

```bash
cp includes/config.sample.php includes/config.php
```

编辑 `includes/config.php`，填入你的数据库信息：

```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'excel_query');
define('DB_USER', 'root');
define('DB_PASS', 'your_password');
```

### 3. 创建数据库

```sql
CREATE DATABASE excel_query CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE excel_query;
```

导入 `sql.sql`（包含 users、excel_files 表结构）。

### 4. 创建上传目录

```bash
mkdir -p uploads/excel
chmod 755 uploads
```

### 5. 访问安装页面

浏览器打开 `install.php`，按提示完成安装（创建管理员账号等）。

## 目录结构

```
├── index.php              # 用户端首页（搜索+结果）
├── export.php             # CSV下载/打印（GET参数）
├── install.php            # 安装向导
├── admin/                # 管理端
│   ├── login.php          # 管理员登录
│   ├── dashboard.php      # 管理面板
│   ├── users.php          # 用户管理
│   ├── upload.php         # 上传Excel文件
│   ├── edit_user.php      # 编辑用户（独立页面）
│   └── settings.php       # 系统设置
├── user/                 # 用户端
│   ├── login.php          # 用户登录
│   ├── register.php      # 用户注册
│   └── change-password.php
├── includes/             # 核心类
│   ├── config.php        # 数据库配置（部署时修改）
│   ├── database.php       # PDO 数据库操作
│   ├── auth.php           # 管理端认证
│   ├── user-auth.php      # 用户端认证
│   ├── user-manager.php   # 用户CRUD
│   ├── excel-reader.php   # Excel文件读取+搜索
│   └── functions.php       # 辅助函数
├── lib/PHPExcel/         # PHPExcel 库（读取.xls/.xlsx）
├── uploads/excel/        # 上传的Excel文件（自动创建）
├── cache/excel/          # Excel解析缓存（自动创建）
└── sql.sql               # 数据库表结构
```

## 技术要点

| 模块 | 说明 |
|------|------|
| PHP 8.3/8.4 兼容 | 可空参数、setLineEnding 守卫、fputcsv escape 参数 |
| CSV 编码 | UTF-8 BOM + 长数字 `\t` 前缀，Excel 打开不乱码不丢精度 |
| 搜索 | 多关键词空格分隔，preg_split 拆分，跨列匹配 |
| 分页 | GET 请求 AJAX，只更新结果区不刷新整页 |
| 移动端 | `<a>` 标签替代 `window.open`，兼容手机浏览器 |

## 默认账号

安装后通过 `install.php` 创建管理员，用户端账号通过 `register.php` 注册。

## License

MIT

## AI 查询 API

供企业微信机器人等第三方接入，发送「查询类型 关键词」即可自动查询。

### 接口

```
GET api/query.php?key=API密钥&text=养老金 张三
POST api/query.php  (key=xxx&text=养老金 张三)
```

### 参数

| 参数 | 说明 |
|------|------|
| `key` | API 密钥（部署时在 `api/query.php` 或环境变量 `API_KEY` 设置） |
| `text` | 查询内容，格式：`查询类型 关键词` |

### 查询格式

| 发送内容 | 含义 |
|----------|------|
| `养老金 张三` | 在文件名含"养老金"的文件中搜索"张三" |
| `低保 李四` | 在文件名含"低保"的文件中搜索"李四" |
| `防溺水 王五` | 在文件名含"防溺水"的文件中搜索"王五" |

### 返回示例

```json
{
    "success": true,
    "message": "查询完成，共 3 条",
    "text": "文件：2026年养老金发放名单.xlsx\n查询：张三\n共找到 3 条记录\n\n姓名 | 金额 | 发放月份\n---- | ---- | --------\n张三 | 2000 | 2026-01\n...",
    "data": [...],
    "total": 3,
    "file": "2026年养老金发放名单.xlsx"
}
```

### 接入示例（企业微信机器人）

用户发送：`养老金 张三`

机器人调用：
```
GET https://your-domain/api/query.php?key=yourkey&text=养老金 张三
```

返回 JSON，机器人提取 `text` 字段回复用户即可。
