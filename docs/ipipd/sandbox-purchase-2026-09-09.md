# IPIPD 沙箱真实采购阶段记录（2026-09-09）

结论：真实目录导入、原生下单、余额支付和一次上游采购已验证；**自动交付验收尚未通过**。沙箱返回订单已完成、实例已激活，但两种查询均未返回 `autoRenew`，模块保留人工核实状态，没有将未知值当成关闭自动续费。当前不可据此开放销售。

## 范围及结果

用户明确授权使用可补充的沙箱测试余额。本轮只访问本地独立 IDCsmart 10.7.1 站点与 `https://api-sandbox.ipipd.com`，没有操作 keidc 远程站点、生产 API 或真实支付网关。

| 项目 | 实测结果 |
| --- | --- |
| 环境 | PHP 7.3.33 / MySQL 5.7.44，整站原生路由及模型 |
| 上游接口 / 本地商品 | server #7 / product #7 |
| 本地订单 / Host | #19 / #19 |
| 采购规格 | 1 个实例，30 天，USA / USACALLAX / ISP 2 |
| 本地付款 | 专用测试客户合成余额 20.00 CNY，经原生 credit 支付后为 0，订单 Paid |
| 上游订单 | `SO2026090909530000005` |
| 创建提交次数 | 1；未因查单冲突再次采购 |
| 上游查询 | 订单 status=3，唯一对应实例 status=2 |
| 本地最终状态 | operation=manual_review，Host=Pending，无已交付记录或开放凭证 |

请求使用 `isTest=false`，表示标准 30 天产品，而不是文档中的免费 1 天试用；API 主机始终是沙箱，不是生产。20.00 是本地测试售价，**不是已核实的上游采购成本**，本轮没有声称已完成成本或余额对账。

原生付款钩子生成持久采购任务，定向 Worker 提交后先保留 processing。遵守下一次查询时间后查单，结果冲突使任务进入 manual_review。未重置任务、提交次数或租约以绕过防重保护。

## 上游字段差异与安全修复

两种查询各返回唯一结果，并按相同 proxyId 关联；以下仅记录不含凭证的字段：

| 字段 | `/openapi/v2/static/orders` 内嵌实例 | `/openapi/v2/static/instances` 实例 |
| --- | --- | --- |
| countryCode / cityCode | USA / USACALLAX | USA / USACALLAX |
| status | 2 | 2 |
| ispType | 2 | 缺失 |
| autoRenew | 缺失 | 缺失 |

公开官方文档的 `StaticInstanceV2DTO` 定义了 `ispType` 和布尔值 `autoRenew`，订单内嵌实例也使用该 DTO。参考：[查询实例](https://api-docs.ipipd.com/reference#post-static-instances)、[查询订单](https://api-docs.ipipd.com/reference#post-static-orders)。本轮通过公开文档前端资产读取其嵌入的 OpenAPI 定义，没有执行该 JavaScript。未发现有文档的独立自动续费查询/关闭接口，实例搜索也没有 autoRenew 筛选参数；创建订单没有该参数。

已修复 `PurchaseService::validateDelivery`：在订单中恰好一个实例且身份一致的前提下，实例查询缺少 ispType/autoRenew 时，可以采用**认证订单查询中同一个实例明确返回的值**。双方均有字段时严格检查冲突；null 不视为缺失，不采用本地下单参数或默认值补齐。autoRenew 必须明确为布尔 false 才自动交付。

修复已同步到独立本地安装站点的同名模块文件，未修改 IDCsmart 核心。只读重验当前响应得到 `AUTORENEW_UNVERIFIED`。既有任务历史 last_code 仍为首次失败时的 `RESPONSE_CONFLICT`；没有为改变显示结果而改写历史或重新提交。

## 验证证据

- 7 项新增回归：可信订单补 ISP、补两个缺失字段；双方缺失/为 null 的自动续费值、ISP 冲突、自动续费冲突、不同实例身份均受检查。
- 最新隔离回归：采购 54、目录 MySQL 12、模块 30、原型/原方法 26、客户 JS 6，合计 **128 通过，0 失败**。其中原方法 PASS 也可能表示成功复现风险，不代表核心已修复。
- 实际 HTTP `VerifyHeld`：本人看到人工核实且不可读取凭证，显式凭证读取没有返回凭证并带 no-store；其他客户请求被 403 拒绝；重复付款被拒绝，重放付款钩子及 Worker 没有新增采购或交付，attempts 仍为 1。
- 最终 `Inspect` 再次确认 order/Host #19、manual_review、Pending、attempts=1。该命令的 passed 仅表示检查通过，**不表示完成交付**。

完整隔离输出：[128 项回归记录](D:/PR/docs/ipipd/sandbox-purchase-regression-2026-09-09.txt)。此前 32 项整站 HTTP 检查属于上一轮，不冒充本轮自动交付成功。

## 现场保留与复查

- 商品 #7 已恢复 hidden=1、qty=0，不开放销售。主站 127.0.0.1:18731 保持采购关闭；临时测试站 18733 已停止，未启用全局 cron 或邮件/短信发送器。
- 已购买的沙箱实例保留，用于核验原订单；没有删除、续费或再次购买。自动续费状态仍未知，不能宣称已关闭。
- 使用站点已加密保存的上游测试凭据，不将 App Secret 写入脚本或报告；诊断只输出字段类型及选定的非敏感值，不打印代理连接凭证。
- 独立凭证加密密钥保存在 `D:/ipipd-local-validation-runtime/sandbox-delivery-key.dpapi.xml`，由 Windows DPAPI 保护，位于 Web 根目录外。不要删除或替换该文件；迁移时需要专门设计安全密钥迁移流程。

可在本地重复执行的检查：

```powershell
& 'D:/PR/tools/ipipd-validation/sandbox-purchase.ps1' -Action Inspect
& 'D:/PR/tools/ipipd-validation/sandbox-purchase.ps1' -Action Diagnose
& 'D:/PR/tools/ipipd-validation/sandbox-purchase.ps1' -Action VerifyHeld
```

这些模式关闭采购写门禁；Diagnose 只允许现有订单/实例搜索请求，VerifyHeld 会重放本地付款检查及受保护的既有任务，但不允许上游创建。Prepare/Step 有采购写能力，不应为了排除字段问题盲目重跑。当前没有人工核实任务的可审计恢复入口；字段问题解决后应实现并验证**只恢复原订单查询、不重新创建**的受控路径，再验收交付。

## 必需的上游确认

可转发给 IPIPD 技术支持（无需提供 App Secret）：

> 沙箱订单 SO2026090909530000005 已完成。POST /openapi/v2/static/orders 的 instances[0] 与 POST /openapi/v2/static/instances 的 records[0] 都没有返回 autoRenew，但文档 StaticInstanceV2DTO 定义它为 boolean。请确认字段省略时的正式语义，并返回明确 true/false，或提供有文档的自动续费查询及关闭接口。另，实例查询缺少 ispType，订单内嵌实例返回 ispType=2。我们需要可靠确认不会自动续费扣余额，才能完成自动交付验收。

收到明确接口契约/修正响应后，继续使用原订单完成查询恢复、凭证加密落库、客户实际展示与防越权验收。当前暂停的是自动交付，不是目录导入、原生支付或采购受理。
