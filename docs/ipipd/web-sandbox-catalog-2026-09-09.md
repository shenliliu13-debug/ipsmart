# 已安装站点：真实 IPIPD 沙箱目录与导入

日期：2026-09-09。结果：已把用户提供的测试凭据配置到独立本地 IDCsmart 10.7.1，通过真实管理员登录、原生接口保存、模块路由完成账户查询、字典查询、库存预览与隐藏商品导入。此轮不是模拟上游响应，但仍没有支付或采购。

## 配置位置与边界

- 站点：`D:/ipipd-local-validation-runtime/web-test-20260908`。
- 数据库：`ipipd_validation_20260908_185256_194914`，仅本机 MySQL 5.7 的 33571 端口。
- 新接口 #7：`IPIPD SANDBOX READONLY VALIDATION`；固定目标 `https://api-sandbox.ipipd.com`。
- 原模拟接口 #6 保留，未改变它的身份或已绑定商品。
- AppId 与 AppSecret 通过临时 CLI 进程环境传入，随即从该进程环境清除。原生 ServerModel 将 AppSecret 加密保存在 server.password，不写入模块源码、测试脚本或报告。
- 这是站点密钥参与的可逆加密，并非外部密钥库；本地站点、数据库和配置文件仍须一起保护，不可把整套测试目录公开。后续复验可复用数据库中的凭据，无须重新在命令里提供。
- 本机 18731 进程在配置密钥前已按全部 IPIPD 开关关闭的设置重启，不继承测试密钥。未启动 18732、cron、支付网关或通知发送器。

## 真实查询结果

实际由安装站点中的模块发起 4 个沙箱 GET：账户、标签、业务类型、可用库存。上游 TLS 证书和主机名校验保持开启，拒绝重定向；没有调用上游 POST。

- 账户连接检查成功，使用的是站点保存并解密后的凭据，不只是 CLI 内存直接签名。
- 标签：4 个；业务类型：23 个。
- 库存条件：`countryCode=USA`、`ispType=2`、`tag=NONE`，业务类型未限定。
- 本次返回并通过模块规范化的有库存记录：2 项，均属于上游返回的 `tiktok` 业务类型。
- 这是该条件下的沙箱快照，**不是全部上游目录、生产库存或已预留资源**。返回的 999 库存不能用来承诺真实交付。

## 导入结果

预览阶段没有增加商品。选中两项后，通过模块 HTTP import → 原生 ProductModel 创建以下商品：

| 商品 ID | 城市代码 | 业务类型 | 上游库存快照 | 本地状态 |
| --- | --- | --- | --- | --- |
| 7 | USACALLAX | tiktok | 999 | 隐藏、库存 0、自动开通关闭 |
| 8 | USANYSNYC | tiktok | 999 | 隐藏、库存 0、自动开通关闭 |

两项保留 `USA / ISP 2 / NONE` 的完整资源映射，归入原生二级分组“云”(#2)，关联新沙箱接口 #7。

用于验证的本地零售价：30 天 20.00、60 天 38.00、90 天 54.00，单位为本地配置的 CNY。这些是**测试占位售价，不是上游成本、正式定价或自动汇率结果**。

相同预览令牌与参数重复导入，返回同一批商品。导入前后，订单、Host、交易流水、采购快照、采购操作及交付表数量均未变化。

测试结束对本地 runtime、sessions 和根目录日志进行原密钥匹配扫描，明文匹配数为 0；输出未包含原始响应、签名、JWT 或凭据。

## 查看与复验

- [商品 #7 的模块页面](http://127.0.0.1:18731/gkctlrjs/product_api.htm?id=7)
- [商品 #8 的基础信息](http://127.0.0.1:18731/gkctlrjs/product_detail.htm?id=8)
- [脱敏验证输出](D:/PR/docs/ipipd/web-sandbox-catalog-results-2026-09-09.json)
- [只读查询及隐藏导入脚本](D:/PR/tools/ipipd-validation/web-sandbox-catalog.php)

已配置好凭据后，可在 PowerShell 复跑，脚本会查询真实沙箱并尝试导入最多 2 项，已有映射由模块保留：

```powershell
& 'D:/PR/tools/ipipd-validation/local-web.ps1' -Action Start
$env:IPIPD_TEST_WEB_SANDBOX='1'
try {
    & 'D:/ipipd-local-validation-runtime/php73/php.exe' 'D:/PR/tools/ipipd-validation/web-sandbox-catalog.php'
} finally {
    Remove-Item Env:IPIPD_TEST_WEB_SANDBOX -ErrorAction SilentlyContinue
}
```

不要把“读查询+隐藏导入”脚本当成纯无副作用查询：它会登录本地后台、保存预览记录，以及按当前资源创建不存在的隐藏商品；不会覆盖已有商品名称和售价。没有库存时停止，不伪造库存完成导入。临时环境变量只在首次配置或用户授权更新测试密钥时需要。

## 未完成的下一阶段

本轮验证的是“本地站点保存密钥 → 真实沙箱 GET → 原生隐藏商品导入”。没有上游订单创建、扣减沙箱余额、异步交付、真实支付成功回调或续费验收。不可据此开启正式销售。若要进入单笔沙箱采购，应先确认沙箱扣费性质、资源/周期、金额上限和测试后的处理方式。
