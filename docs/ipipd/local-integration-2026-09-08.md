# IPIPD 本地隔离联调报告

日期：2026-09-08。结论：v0.1 的查询与隐藏商品导入已完成本轮本地验证；不代表支付、采购、交付、续费或完整网站已验收。未部署、未改动 keidc.net 测试站。

## 本轮结果

| 验证层次 | 实际执行环境 | 结果与边界 |
| --- | --- | --- |
| 模块自动化 | PHP 7.3.33，实际模块类，模拟 HTTP/内存仓库 | 30 通过，0 失败 |
| 原生行为与操作原型 | PHP 7.3.33，原方法提取/隔离依赖、SQLite 原型 | 26 通过，0 失败；部分用例是成功复现原平台风险，不是风险已修复 |
| 数据库集成 | PHP 7.3.33 + MySQL 5.7.44，工作区原生 ORM/商品模型 | 12 通过，0 失败；外围配置、缓存、审计、插件 hook 为替身 |
| 真实 IPIPD 沙箱 | PHP 7.3.33，实际模块签名与 cURL，TLS 校验开启 | 4 项只读 GET 成功；未执行写接口 |
| 语法与兼容回归 | PHP 7.3.33、Node；另在 PHP 8.3.30 回归 | 17 个 PHP 文件及 JS 语法通过；8.3 下原生/原型 26 项通过 |

本轮 PHP 7.3 本地自动化合计 68 项，不把 4 次真实请求混算为单元测试。完整输出：[本地测试记录](D:/PR/docs/ipipd/local-test-results-2026-09-08.txt)。

## 真实沙箱请求记录（脱敏）

固定目标：`https://api-sandbox.ipipd.com`。通过临时进程环境变量传入用户提供的沙箱凭据；未将真实 AppId、AppSecret、签名或原始账户响应写入文件。

| GET 路径 | HTTP / 业务码 | 安全摘要 |
| --- | --- | --- |
| `/openapi/v2/account` | 200 / SUCCESS | 签名与账户查询成功，不记录账户资料或余额 |
| `/openapi/v2/static/tags` | 200 / SUCCESS | 4 个标签 |
| `/openapi/v2/static/business-types` | 200 / SUCCESS | 23 个业务类型 |
| `/openapi/v2/static/locations/available` | 200 / SUCCESS | USA、ISP 2、NONE：2 条返回记录，2 条有库存并通过模块规范化 |

这是指定查询条件当时的结果，不是全部目录、库存承诺、售价验证或可采购证明。没有充值、创建订单、续费、暂停、销毁或改动上游配置。只读脚本：[sandbox-readonly.php](D:/PR/tools/ipipd-validation/sandbox-readonly.php)。

## 真实数据库覆盖范围

集成脚本没有加载站点配置、app/common.php 或启动完整网站。从工作区 `public/install/idcsmart.sql` 只提取 9 张允许的原生表 CREATE TABLE，未执行原有 DROP 或种子数据。模块三张表通过实际 `Schema::install()` 创建。

实际执行 `ThinkCatalogRepository`、`CatalogService`、ThinkPHP ORM、`ProductModel` 的创建/配置/设价，以及原生通知组关联方法。使用另一条 PDO 连接核验提交与回滚可见性，使用两个独立 PHP 进程执行重复导入。

12 项检查覆盖：重复建表不损坏预览、预览不创建商品、隐藏/零库存/禁止自动开通、价格周期、通知组关联、精确重复提交、改价意图冲突、保留人工名称与价格、第二项创建后失败整批回滚、停用接口阻断、真实行锁、同令牌及不同令牌的双进程去重、名称长度边界、商品脱离接口时拒绝重建。

最后完整运行数据库：`ipipd_validation_20260908_090829_3ad92a`。调试及最终测试数据库均在独立数据目录中保留；没有删除用户数据。连接仅为 `127.0.0.1:33571`。测试账户只获测试库前缀权限与关闭该实例权限，root 账户锁定。验证结束后已正常关闭该专用实例，确认 33571 不再监听；既有 Laragon 服务未动。

注意：外围 hook 的外部副作用不能由 MySQL 回滚，真实站点插件组合仍需验收。测试使用 Windows CLI；宝塔 Linux 的 PHP 扩展、授权组件、反向代理、后台鉴权、路由缓存和浏览器完整操作链尚未验证。

## 本轮修正

1. 测试工具使用的 `proc_open` 数组命令形式不兼容 PHP 7.3。已按 PHP 版本选择调用方式，对参数逐个转义，Windows 使用 bypass_shell，并传递当前 php.ini。双进程原型已在 7.3 与 8.3 回归通过。未修改原平台代码。
2. 原生商品名称列为 `varchar(100)`，模块原校验仅限制 240 字节，会放过 101 个 ASCII 字符。已同时限制 100 字符 / 240 字节，前端设置最大长度，新增 M30 与 D11 测试防止截断或 SQL 中途失败。

## 便携环境与复跑

专用目录：`D:/ipipd-local-validation-runtime/`。没有替换 Laragon、修改全局 PATH 或注册 Windows 服务。PHP 使用本机已有 CA bundle，未关闭上游 HTTPS 证书验证。

软件来自官方 HTTPS 下载地址：[PHP Windows 归档](https://downloads.php.net/~windows/releases/archives/php-7.3.33-nts-Win32-VC15-x64.zip)、[MySQL 5.7.44 归档](https://cdn.mysql.com/archives/mysql-5.7/mysql-5.7.44-winx64.zip)。以下是实际下载文件的 SHA-256 留档，不宣称已与独立官方校验清单比对：

```text
php-7.3.33.zip
5eaf3cad80e678623f222a42c99bcefcc60eea359d407fb51e805afdb3b13e5e
mysql-5.7.44.zip
aed661fe8120254a1dc30f5a4d5de346681922f4847cf025e2d4084eca78e70e
```

测试实例已初始化。需要复跑时先确认 33571 未被占用，再启动已有数据目录；不要再次执行初始化或连接现有 Laragon 数据目录：

```powershell
if (Get-NetTCPConnection -LocalPort 33571 -State Listen -ErrorAction SilentlyContinue) { throw '测试端口已被占用' }
Start-Process -WindowStyle Hidden -FilePath 'D:/ipipd-local-validation-runtime/mysql57/mysql-5.7.44-winx64/bin/mysqld.exe' -ArgumentList '--no-defaults','--basedir=D:/ipipd-local-validation-runtime/mysql57/mysql-5.7.44-winx64','--datadir=D:/ipipd-local-validation-runtime/mysql57-data','--bind-address=127.0.0.1','--port=33571','--skip-name-resolve','--log_syslog=0','--explicit-defaults-for-timestamp','--tls-version=TLSv1.2','--log-error=D:/ipipd-local-validation-runtime/mysql57-error.log'
```

待实例就绪后，按 [验证工具说明](D:/PR/tools/ipipd-validation/README.md) 执行三组测试。完成后关闭该专用实例，不要将旧版本服务对外开放。上游真实凭据只在需要重复只读验证时临时提供，不写入此文件；固定 MySQL fixture 密码不是上游或网站凭据。

## 下一步及未完成事项

下一开发阶段是持久化采购操作记录、支付后唯一认领、异步查单恢复与客户交付，再实现专用续费；目前均未开放。应先完成本地模拟履约与失败恢复，再做明确范围内的沙箱写接口验收。当前禁止通过手工取消隐藏、修改库存或移除阻断方法提前销售。

现有沙箱密钥足以继续只读验证；发生实际沙箱采购前，仍需明确测试商品、周期、预算/扣款性质和清理规则，不因拿到密钥就自动下单。
