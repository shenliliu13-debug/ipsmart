# 管理员恢复交付按钮（2026-09-15）

## 完成范围

本地安装站点 `D:/ipipd-local-validation-runtime/web-test-20260908`，PHP 7.3.33 / MySQL 5.7.44。

入口：后台左侧“IPIPD 上游管理”上方的“同步已有上游订单 / 恢复交付”。产品详情的 IPIPD 采购记录区域提供进入该面板的链接。选择 Host、核对订单及客户、填写核实原因、点击按钮、页内二次确认。不会要求把原生标识重新输入为上游订单号。

新增模块 POST `DIR_ADMIN/v1/ipipd/host/:host_id/recover`，沿用原生 CheckAdmin 身份验证，再限制管理员 ID 1；请求只接受 reason 和布尔 confirm，不接受上游编号、沙箱例外或任意覆盖字段。前端显示使用 textContent，无 HTML 注入。响应禁止缓存、不返回代理凭据。

模块 `RecoveryAction` 复用未改动的 `PurchaseService::recoverExisting`，操作者来自登录身份，强制 sandboxMissing=false。运行时使用独立恢复开关，恢复网关的创建订单能力固定为 false，即使其他代码开启采购开关也不能从这里采购。IPIPD 查单/实例接口采用 POST 查询，不能把这些查询称为 HTTP GET；它们不创建订单。

## 保留的安全边界

- 实际恢复只接受已有采购快照、提交次数 1、manual_review、本地 Pending、无既有交付、无并发租约的订单。订单付款、退款、产品/客户/接口归属和上游资源继续由原服务逐项校验。
- 已经 delivered 且存在交付记录时直接返回，不重新查上游，不修改既有交付、IP 或状态。此按钮不是已开通资源的实时刷新工具。
- ready、processing、uncertain、failed_confirmed 等状态不由这个按钮强制转为 Active。若查询返回仍在处理/结果未知，明确提示，不伪称完成；本按钮不会启动自动任务。
- 上游 autoRenew 缺失仍需人工核实；网页没有沙箱豁免选项。保留 #19 以前那次沙箱授权记录，不重新申请或扩展例外。
- 复用模块恢复审计保存实际恢复的操作者、原因及结果；原生操作日志另记网页请求、结果/拦截（不记录原始 API 响应、密码或输入原因）。已交付重复操作不新增模块恢复审计。
- 只显示最近 100 条本地采购记录；没有批量操作、自动轮询、销售、采购、通知、续费或暂停。

## 验证结果与证据边界

| 测试 | 通过 | 类型 |
| --- | --- | --- |
| recovery-action-tests.php | 17 | 输入边界、超级管理员、独立默认关闭开关、拒绝例外和伪造关联、结果文案 |
| recovery-ui-tests.js | 5 | 模拟 DOM/API：初始化、二次确认、取消、输入变化失效、关闭状态、双击和丢响应 |
| purchase-tests.php | 77 | 隔离 MySQL、真实恢复服务和 ORM、模拟上游；包含新网页动作严格拒绝缺失字段、修正证据后成功、重复操作不重复采购/交付 |
| recovery-web-tests.ps1 | 10 | 实际本地 HTTP：已交付 #19 幂等、匿名拒绝、无效 Host、伪造/未确认参数拒绝、禁止缓存、九张业务表内容不变 |
| admin-order-info-tests.php | 7 | 原生标识无重复输入、采购信息转义、权限及空状态 |
| catalog-ui-tests.js / client-ui-tests.js | 5 / 7 | 原有导入及客户界面模拟回归 |
| run.php | 26 | 隔离原生契约及执行前后核心文件哈希检查 |

实际浏览器重新登录本地后台，从左侧菜单进入新面板，选择“Host #19 / 订单 #19 / 已交付”、填写验收原因并点击二次确认，页面显示“已交付。已有交付不会重复执行，也不会重新采购；已交付订单不会重新查询上游。诊断：DELIVERED”。不是直接调接口代替这一浏览器操作。

验证后的真实安装数据库仍只有一条采购操作、一条交付、一条原有恢复审计；商品、产品、菜单、接口、订单、交易、商品映射、采购操作和交付九张表哈希保持一致。原生网页恢复日志产生九条（含 HTTP 输入拦截和重复验证）。没有新上游采购。

没有把已交付 #19 人为改回失败来演示恢复。真正从 manual_review 到 delivered 的路径以隔离数据库及模拟上游验证，不声称本轮对真实沙箱发生了一次新的恢复交付。

## 部署及回退

运行文件只涉及 `public/plugins/server/ipipd` 内的路由、管理员控制器、RecoveryAction、PurchaseRuntime、AdminOrderInfo、恢复模板/脚本，以及 `public/plugins/addon/ipipd_manager/template/admin/index.html`。没有修改 IDCsmart 核心文件、原生订单付款逻辑或原生数据库结构。

更新前旧文件备份：`D:/ipipd-local-validation-runtime/backup-recovery-ui-20260915`。新文件原本不存在，备份不包含它们。服务模块及入口插件需一同部署；沿用已有 PurchaseSchema 恢复表，不自动执行迁移。

本地独立站点已使用 `tools/ipipd-validation/local-web.ps1 -Action Recovery` 重启：仅开启交付读取和管理员恢复，加载原 DPAPI 保存的密钥，销售、采购写、worker 和通知仍关闭。运行 `-Action Delivery` 可关闭恢复接口，继续允许查看已有交付；不要生成新密钥覆盖原密钥。正式站点尚未部署。
