# 客户产品信息不可见：本地诊断

后续已按用户授权修复本地数据库兼容配置，客户列表与详情恢复 HTTP 200，12 项客户检查与 4 项后台检查通过。见 [修复记录](D:/PR/docs/ipipd/customer-visibility-fixed-2026-09-09.md)。以下保留修复前诊断。

用户报告登录客户账号后看不到产品信息。本轮只执行诊断，没有修改数据库 SQL 模式、核心代码、产品归属、履约门禁或采购状态。

## 已复现的事实

使用真实购买测试账号 `ipipd-purchase@example.invalid` 登录本地 18731，原生 `/console/v1/host`、`/console/v1/client/host` 和 `/console/v1/host/19` 均 HTTP 500。所以不能用未开通、商品隐藏或账号错误解释此次产品信息读取失败。

CLI 内重放经过真实登录取得 JWT 的相同只读 HTTP 请求，以进程内异常处理器捕获底层错误，不开启站点 APP_DEBUG，不输出 SQL、令牌或堆栈参数：

- `/host`：SQLSTATE[42000]，异常明确包含 ONLY_FULL_GROUP_BY；调用点为原生 HostModel.php:1065。
- `/host/19`：同类 ONLY_FULL_GROUP_BY 异常；调用点为原生 SelfDefinedFieldModel.php:884（showClientHostDetailField）。

本地 PHP 日志另外显示异常渲染需要的 `public/clientarea/template/pc/default/NotFound.php` 不存在，导致错误页面再次异常；该现象不是上述 SQL 报错的根因。

## 分开处理的交付状态

购买账号访问 `/console/v1/host/19/view` 成功，但模块文字是“该产品尚未开放自动交付，请联系管理员”。主站履约门禁关闭，模块 delivery 接口返回 503。即使修复原生列表/详情 500，目前也不能声称会显示已交付 IP/密码；既有采购仍需人工核实。

产品归属为客户 #4，实际购买账号与早期目录测试账号 `ipipd-local@example.invalid` 不同。诊断旧账号不能访问 Host #19 的模块内容，但正确购买账号同样遇到原生接口 500，确认不是仅账号不匹配。

## 范围及下一步

诊断脚本：`tools/ipipd-validation/customer-visibility-check.php` 和 `customer-error-probe.php`，仅固定本地登录和白名单读取请求，不访问上游，不付款，不采购，不开放凭证。诊断没有完成修复。

下一步应修正专用本地测试数据库的兼容配置，保留其他 SQL 模式，不修改用户其他 MySQL 实例；复验真实客户的列表、详情和归属隔离。另核实原始发行包的异常模板路径。整个处理不应通过重购、把 Pending 强改 Active 或放宽自动续费校验来解决。
