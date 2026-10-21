# 客户产品信息读取修复

2026-09-09，按用户要求修复本地客户产品列表和详情的 HTTP 500。

## 变更

仅修改 `tools/ipipd-validation/local-web.ps1` 的专用 MySQL 5.7 启动参数，在固定 127.0.0.1:33571 实例使用以下 SQL 模式：

```
STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION
```

与修复前实际 global/session 模式相比，只移除 ONLY_FULL_GROUP_BY。其余严格模式保留，SQL 模式没有清空。未修改 IDCsmart 核心查询。此兼容设置允许原生非完整 GROUP BY 查询运行，并不代表这些查询具备严格分组语义；今后核心升级支持完整分组后可重新启用。

已通过既有受保护 Stop/Start 脚本重启该专用 MySQL 和本地 PHP。没有删除数据库、修改记录或触碰两个 Laragon MySQL 8.4 进程（原进程 ID 18080、20624 均保留）。配置写入启动脚本，通过该脚本重启会继续生效；没有修改机器级 my.ini 或其他实例配置。

## 实测

- 真实购买账号的 `/console/v1/host`、`/host?tab=using`、`/client/host` 均 HTTP 200，返回唯一产品 #19（商品 #7），状态 Pending。
- `/console/v1/host/19` HTTP 200，返回对应产品名称与状态。
- 另一个测试账号的列表不含 #19，详情不返回该 Host，模块区域拒绝访问。
- 本地模块交付仍关闭（503）；客户普通模块区域提示未开放交付。这是原有门禁，不是本次读取故障。
- 后台上游订单关联依然存在，采购 manual_review、attempts=1。
- 重启后重新连接查询 global 和 session SQL 模式均符合上述设置。

`customer-visibility-check.php` 已由诊断输出升级为可失败退出的 12 项断言，全部通过；另 4 项后台真实 HTTP 检查通过。本轮没有执行购买、扣款、上游查单或凭证读取，也没有声称通过自动交付验收。

浏览器已打开本地 `http://127.0.0.1:18731/productdetail.htm?id=19`，未登录会正常跳转 `/login.htm`。浏览器内未登录购买账号，登录后布局未做视觉验收；数据链路已通过真实登录 HTTP 检查。

此前发现的缺失异常模板 NotFound.php 未在本轮修补；它只影响其他错误的渲染，不再阻塞本次成功的列表/详情请求。未用新建异常页掩盖原始 SQL 错误。

复查：

```powershell
& 'D:/ipipd-local-validation-runtime/php73/php.exe' 'D:/PR/tools/ipipd-validation/customer-visibility-check.php'
& 'D:/PR/tools/ipipd-validation/admin-order-info-web-tests.ps1'
```
