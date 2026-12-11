================================================================
 PHPExcel → PHP 8.3 兼容补丁说明
================================================================

【问题根因】
PHPExcel 1.8 使用已被 PHP 8.0 移除的花括号偏移语法：
    $str{0}          （字符串取字符）
    $this->_f{0}     （属性取字符）
PHP 8 解析阶段即报致命错误：
    Parse error: syntax error, unexpected token "{", expecting ")"
（服务器报错位置：String.php 第 532 行）

【补丁内容】（仅改动 lib/PHPExcel 内 52 个文件，项目代码零改动）
1. 花括号偏移 → 方括号偏移（440 处）
   $str{0}      → $str[0]
   $this->_f{0} → $this->_f[0]
   字符串插值 {$var} 语法不受影响（已验证）
2. 动态属性类加 #[\AllowDynamicProperties] 注解（8 类）
   消除 PHP 8.2+ 的动态属性弃用警告
3. WorksheetIterator 加 #[\ReturnTypeWillChange] 方法注解
   消除 Iterator 兼容性弃用警告
4. setConditionalStyles 参数顺序修复
   消除"可选参数在必需参数前"的弃用警告

【验证记录】（便携 PHP 8.3.37 实测）
- 564 个 PHP 文件 php -l 全量语法校验：0 错误
- 写入 xlsx：成功（含样式/列宽/合并单元格）
- 读取 xlsx / xls(Excel5) / CSV：全部正常，中文数据无损
- E_ALL 错误级别下运行：0 警告 0 弃用

【部署方法】
1. 备份线上 lib/PHPExcel 目录
2. 用本包内 lib/PHPExcel 覆盖线上同名目录
   （或上传整个 tp 目录覆盖站点根目录）
3. 完成，无需改任何项目代码

【可选】若线上仍出现零星弃用提示（不影响运行），
可在 includes/config.php 开头加一行：
    error_reporting(E_ALL & ~E_DEPRECATED);

【后续建议】PHPExcel 已停止维护（后继为 PhpSpreadsheet），
当前补丁可稳定运行；长期建议迁移 PhpSpreadsheet，
迁移涉及改写 5 个调用文件 + 引入 vendor 依赖，可另行安排。

================================================================
 追加修复（上传数据库报错）
================================================================
【问题】上传文件后报：
  SQLSTATE[42S22]: Column not found: 1054 Unknown column 'filename'
【根因】includes/file-upload.php 的 INSERT 引用了表结构中
  不存在的 filename 列；且漏填 NOT NULL 的 file_size 列。
【修复】INSERT 改为与 sql.sql 的 excel_files 表完全对齐：
  (original_name, file_path, file_size, file_type, uploader_id)
【部署前自检】在数据库执行：
  DESCRIBE excel_files;
  确认列名为：id, original_name, file_path, file_size,
  file_type, uploader_id, upload_time, status, description
  若你的表结构与此不同，请先按 sql.sql 重建或 ALTER 对齐。

================================================================
 追加修复二（乱码问题）
================================================================
【问题】admin/settings.php 等页面显示乱码
【根因】4 个文件内容实际是 GBK 编码，但页面声明 charset=UTF-8，
  浏览器按 UTF-8 解析 GBK 字节导致乱码：
    index.php / admin/settings.php /
    tools/create-import-template.php / views/admin/dashboard.php
【修复】全部转码为 UTF-8（无 BOM），charset 声明保持 UTF-8 不变
【验证】全项目复扫：0 个非 UTF-8 文件
