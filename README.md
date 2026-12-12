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
├── readme.html            # 使用说明页（网页查询/API/企微/QQ机器人配置）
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
| `key` | API 密钥（后台「API接入」页查看/重新生成，或在 `includes/config.php` 的 `API_KEY` 设置；未配置或为 `changeme` 时接口拒绝服务） |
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

## 企业微信回调（自建应用 / 智能机器人）

`api/wecom.php` 是企业微信自建应用的回调中间层：成员在应用里发「查询类型 关键词」（如 `低保 张三`），本站验签解密、内部查询后被动回复结果文本。非文本消息回复使用说明。

### 配置步骤

1. 后台「API接入」页填写企业微信配置并保存（或手动改 `includes/config.php`，模板见 `includes/config.sample.php`）：
   - `WECOM_CORP_ID`：企业 ID
   - `WECOM_AGENT_ID`：自建应用 AgentId
   - `WECOM_SECRET`：自建应用 Secret（被动回复可不填，主动发消息时用）
   - `WECOM_TOKEN` / `WECOM_ENCODING_AES_KEY`：回调 Token 与 EncodingAESKey，与企微后台一致
   - `WECOM_ALLOWED_USERS`（可选）：允许查询的成员 UserID 白名单，逗号分隔，空 = 不限制。名单数据敏感，建议填写
2. 企业微信管理后台 → 应用管理 → 自建应用 → 接收消息 → 设置 API 接收：
   - URL：`https://你的域名/api/wecom.php`（本站为 `https://tp.huawei.ypvps.com/api/wecom.php`）
   - Token / EncodingAESKey：填与本站 config 相同的值（EncodingAESKey 为 43 位）
   - 保存时企微会发 GET 验签请求，本站解密 echostr 返回明文即验证通过
3. 未填写上述配置时，回调接口返回 503「企业微信回调未配置」，不影响网页与 API 查询。

智能机器人（API 模式、URL 回调）同样可用：创建机器人时只填 URL / Token / EncodingAESKey 三项（无 CorpID / AgentID / Secret，后台「API接入」页对应项留空即可）；EncodingAESKey 须为纯字母数字 43 位（含 `+`、`/` 会被企微拒绝）。智能机器人消息为 JSON 格式，回复由本站同步加密返回 stream 类型消息。

查询日志写在 `cache/wecom.log`（时间 / 成员 / 查询词 / 结果条数，不记录密钥与结果数据）。企微文本消息上限 2048 字节，结果过长会自动截断并提示缩小关键词。


## 后台「API接入」页

管理员登录后，顶部菜单「API接入」（`admin/api-config.php`）集中管理接入配置，不必手改配置文件：

- **API 查询接口**：接口地址一键复制；API 密钥掩码显示，点击「显示/复制」才取回；「重新生成密钥」生成随机强密钥写入 `config.php`，旧密钥立即失效。
- **企业微信接入**：回调 URL 一键复制；表单编辑 CorpID / AgentID / Secret / Token / EncodingAESKey / 成员白名单，密钥类字段留空 = 不修改；Token 与 EncodingAESKey（43 位）可一键生成。配置顺序：先在本页保存，再去企微后台填相同 Token / EncodingAESKey 保存验签。
- **调用日志**：展示 `cache/api.log`（API 查询）与 `cache/wecom.log`（企微查询）最近 20 行；保存/重生成动作记 `cache/api-admin.log`。
- 安全：页面需管理员登录，表单带 CSRF token；写入 `config.php` 前自动备份、语法校验失败回滚；密钥不预填进页面源码。

## QQ 查询通道（两个）

### 一、个人 QQ 扫码机器人（NapCat）

服务器上用 Docker 跑 NapCat（QQ 协议端），桥接服务 `tools/qq-bridge/qq_bridge.py` 接收 OneBot11 事件、调用本站查询 API、回复 QQ。管理员在后台「API接入」页扫码登录机器人小号即可，**务必用小号**（个人号自动化有风控/冻结风险）。

部署要点（本站华为云实测配置）：

```bash
# NapCat 容器：端口只绑回环，数据卷持久化登录态，固定 MAC 防设备验证
docker run -d --name tp-napcat --restart unless-stopped \
  --memory=768m --memory-swap=1536m --mac-address 02:42:ac:11:7a:01 \
  -e WEBUI_TOKEN=<随机强token> \
  -v /opt/tp-napcat/config:/app/napcat/config \
  -v /opt/tp-napcat/QQ:/app/.config/QQ \
  -p 127.0.0.1:6099:6099 -p 127.0.0.1:3000:3000 -p 127.0.0.1:3001:3001 \
  mlikiowa/napcat-docker:latest
```

- OneBot 配置（`config/onebot11.json`）：httpServers 开 3000、websocketServers 开 3001（messagePostFormat=array，均设 token）；httpClients 加一条上报到桥接服务 `http://172.17.0.1:3010/onebot`（172.17.0.1 为 docker0 网关）。注意：QQ 登录后 NapCat 可能生成 `onebot11_<QQ号>.json`，若未继承模板，把上述 network 配置同步过去再重启容器。
- 桥接服务：`tools/qq-bridge/qq_bridge.py` 放 `/opt/tp-qq-bridge/`，systemd 单元见 `tools/qq-bridge/tp-qq-bridge.service`（监听 docker0 网关 172.17.0.1:3010，不对公网开放）；OneBot token 放 `/opt/tp-napcat/secrets.env`（600，`ONEBOT_TOKEN=...`）。
- 本站 `includes/config.php` 填 `NAPCAT_WEBUI_TOKEN`（与容器一致，后台页取二维码/登录状态用）；`QQ_ALLOWED_USERS` / `QQ_ALLOWED_GROUPS` 白名单在后台页可填。
- 用法：私聊发「低保 张三」或「查询 低保 张三」；群里 @机器人 发同样格式。非查询格式不回复，群聊未 @ 不响应。日志 `cache/qq.log`。
- 安全：WebUI(6099)/OneBot(3000/3001) 只绑 127.0.0.1，切勿改绑 0.0.0.0；`cache/` 目录须在 nginx 禁止公网访问。

### 二、QQ 开放平台官方机器人

`api/qqbot.php` 是官方机器人 Webhook 回调：op=13 回调验证（ed25519 签名）、群 @ / 单聊 / 频道 @ 事件查询后经官方 API 被动回复。

配置步骤：

1. QQ 开放平台（q.qq.com）创建机器人，拿到 AppID / AppSecret；
2. 后台「API接入」页「QQ官方机器人」区块填好并保存（或改 `includes/config.php` 的 `QQBOT_APP_ID` / `QQBOT_SECRET`）；
3. 开放平台 → 机器人 → 开发设置：回调地址填 `https://你的域名/api/qqbot.php`（本站为 `https://tp.huawei.ypvps.com/api/qqbot.php`），勾选群聊 @ 消息 / 单聊消息事件；保存时平台发 op=13 验证，本站先填好配置才能通过；
4. 群里 @机器人 或私聊发「低保 张三」即可查询。日志 `cache/qqbot.log`。未配置时接口返回 503 提示。

后台「API接入」页现含四块：API 查询接口、企业微信接入、QQ扫码机器人（登录状态/扫码二维码/白名单）、QQ官方机器人（回调地址/AppID/AppSecret），及四类调用日志。

## 更新记录

- 页眉/登录/注册/首页站内链接全部改为根相对绝对路径（如 `/index.php`、`/user/login.php`），修复子目录页面（`/user/`、`/admin/`）下相对路径解析错误；`includes/auth.php` 未登录跳转改 `/admin/login.php`（原写死 `/excel-query-system/...`）；readme.html 顶部写死的 `/tp/` 返回首页改为站内导航，并按新功能（查询 API、企业微信智能机器人/自建应用、QQ 扫码/官方机器人、后台「API接入」页）重写使用说明。
