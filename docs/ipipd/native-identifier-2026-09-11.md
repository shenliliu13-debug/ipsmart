# 上游订单号使用原生标识

本次仅修改 IPIPD 模块代码和本地 Host #19 的 name 数据，不修改 IDCsmart 核心代码、原生模板、接口字段定义或编辑逻辑。

原生 HostModel 的标识使用 host.name，HostValidate 允许最多 100 字符；IPIPD PurchaseApi::identifier 限制上游号为最多 96 个 ASCII 字符。模块采购查询始终使用独立操作记录的 upstream_no/external_no 和实例 proxy_id，不使用可编辑 name。

## 实现

- 新增模块逻辑 UpstreamIdentifier::sync，核实模块、快照、客户、订单、商品、接口身份和提交次数，在事务内只更新 host.name。
- PurchaseService 首次保存上游订单号时，原子同步原生标识；提交响应丢失时，只有通过既有订单身份校验后才同步。不新增上游调用，不重置提交次数。
- 后续查询相同订单号不覆盖管理员手动改名。模块保存的上游关联不随 name 编辑而变化。
- 原生后台标识框保持可编辑；模块 AdminOrderInfo 去掉重复上游订单号框，保留采购状态、诊断、提交次数等记录。
- 本地固定迁移脚本 sync-existing-identifier.php 将 Host #19 的 ser778281852469 改为 SO2026090909530000005，并写原生活动日志。比较更新前后全部 Host 字段，确认只有 name 变化；操作记录完全一致。再次执行幂等，旧标识与预期不符时拒绝覆盖。

## 验证

- 隔离 MySQL 采购回归 76 项通过，含新增 6 项标识测试（首次接受、丢失响应、人工改名、幂等补同步、错归属/并发修改拒绝、缺失订单号拒绝）。
- 后台渲染测试 7 项、真实后台 HTTP 4 项通过。
- 客户主站交付验证 17 项通过；核心契约测试 26 项通过，已检查的核心代码散列保持一致。
- 内置浏览器刷新用户原生后台详情，标识框显示真实上游订单号；下方仅剩采购记录，没有重复订单号输入框。仍为使用中，金额、到期时间不变。

只同步 3 个模块文件：logic/UpstreamIdentifier.php（新增）、logic/PurchaseService.php、logic/AdminOrderInfo.php。安装目录旧版本保留在 D:/ipipd-local-validation-runtime/module-backup-identifier-20260911-112247。没有操作远程站点，没有新采购、续费或更改客户分组。

上游订单号会出现在原生引用标识的位置（例如后台搜索、列表或原生通知）；这是采用原生标识字段的自然结果。自动续费字段缺失的正式环境限制仍未解除，本地销售仍关闭。
