# 已有沙箱订单恢复交付验收

2026-09-11：本地 Host / 订单 #19 已从 Pending / manual_review 转为 Active / delivered。上游订单仍为 SO2026090909530000005，创建提交次数仍为 1，交付记录 1 条。没有再次购买，没有续费或操作正式环境。

## 根因与修改

- 原先校验要求上游明确返回 autoRenew=false，沙箱两个查询均省略该字段，因此停在人工核实。
- 用户已授权沙箱测试及完成这笔已有订单。本次通过 recoverExisting 明确记录操作者、核实原因、历史错误码和沙箱例外。仅允许缺失字段保持未知，不将其写成 false；null、true、冲突和无效连接信息仍然拒绝。
- 例外仅接受精确沙箱源 https://api-sandbox.ipipd.com，只在本次同步查询的租约内生效。生产环境和普通工作进程仍严格校验，不能据此宣布正式自动交付验收通过。
- 恢复只接受已提交一次、有上游订单号、待人工核实、已付且未退款的既有任务。查询恢复不进入 ready、不调用 create/preflight，也不清零提交次数。重复恢复已交付订单不再插入交付或审计记录。
- 新增 module_ipipd_recovery 审计表；原操作的 last_code 更新为 DELIVERED，历史 RESPONSE_CONFLICT 留存在审计 previous_code。凭证用现有密钥加密保存。
- 分离 IPIPD_DELIVERY_READ_ENABLED 与采购/履约开关，reader 无上游访问能力。原生状态回退防护和续费拦截在只读交付模式也继续生效。
- 客户页面展示商品名称、交付状态、IP、端口、到期时间，主动读取账号密码；隐藏按钮、60 秒清除和切换页面隐藏继续有效。人工核实不再写成正在开通。

## 实际结果与范围

本地主站 127.0.0.1:18731 保持销售、履约工作进程、采购写入、通知关闭，只开放交付读取。用户当前产品页已刷新，并实测显示/隐藏凭证按钮。原生栏目通过实时 menu 接口解析当前菜单 ID，没有写回或重建用户导航。

沙箱返回的是私网 IP，页面如实展示。**验收的是上游查询、加密保存、本地状态同步和客户可见性，不是公网代理连通性。** 未对该私网地址发起连接探测。

验证结果：

- PHP 7.3.33 / MySQL 5.7.44：purchase-tests.php 70 项通过（新增恢复 16 项，包含生产拒绝、租约、防重复、事务回滚和只读读取）。
- module-tests.php 33 项；run.php 26 项；client-ui-tests.js 7 项通过。全部模块 PHP 语法检查通过。
- sandbox-purchase.ps1 -Action Recover 成功恢复原订单；-Action Verify 验证真实凭证可解密、其他客户拒绝、重复支付拒绝、交付不重复，Host 保持 Active。
- delivery-main-tests.php 17 项主站真实 HTTP 验证通过：原生菜单列表 Active、原生详情 Active、模块模板、主动读取、匿名/跨客户权限、无缓存响应、单条加密记录、浏览不改变采购任务。
- 内置浏览器实际产品页显示“已开通 · 连接信息已交付”，IP、端口和到期时间可见；点击显示、隐藏凭证成功。凭证没有记录到本报告。

## 运行与回退

重启并保持客户可读（不会开启购买）：

```powershell
& D:/PR/tools/ipipd-validation/local-web.ps1 -Action Delivery
& D:/ipipd-local-validation-runtime/php73/php.exe -c D:/ipipd-local-validation-runtime/web-test-20260908/php-web.ini D:/PR/tools/ipipd-validation/delivery-main-tests.php
```

Delivery 只重启本地 18731 PHP；已有 MySQL 保留。使用原 DPAPI 密钥，不生成替代密钥。Stop 后用 Start 启动仍默认全部关闭；需要交付读取时使用 Delivery。

维护用恢复入口目前为服务器端方法和固定本地 CLI（sandbox-purchase.ps1 -Action Recover），**没有新增后台“恢复交付”按钮**。CLI 固定本地库、Host 19、server 7、上游订单号，传输只允许订单/实例查询两个地址，采购写门禁关闭。不要用 Prepare/Step 排查已提交的订单。

同步了 9 个模块文件，安装前旧文件保存在 D:/ipipd-local-validation-runtime/module-backup-recovery-20260911-090132。未修改 IDCsmart 核心文件或在线测试站，未改动商品价格、分组、可售库存或客户导航。保留现有凭证密钥和交付/审计数据；不要通过删除数据或替换密钥“回退”。

仍待正式投产前完成：正式 autoRenew 语义确认与策略、受权限保护的后台恢复操作入口、生产环境可用资源交付验收、续费等生命周期实现。当前不开放销售。
