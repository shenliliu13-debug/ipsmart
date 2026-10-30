# IPIPD 客户连接账号密码重置（2026-10-30）

## 范围

客户产品详情页在交付信息区增加“重置账号密码”。该操作只更换当前已交付 IPIPD 实例在上游的连接用户名和密码，并把新值重新加密写回本模块的交付记录。

不创建上游订单、不扣款、不续费、不改变 IP、端口、到期时间、原生账单或 IDCsmart 核心数据。

## 安全条件

- 路由：`POST /console/v1/ipipd/host/:host_id/credentials/reset`
- 使用 IDCsmart 原生客户身份中间件。
- 调用上游前再次校验 Host 归属、订单/子项、IPIPD 快照、接口指纹、交付记录和操作状态。
- 仅允许 `Active`、未删除、未过期且操作为 `delivered` 的 Host。
- 独立门禁 `IPIPD_CREDENTIAL_RESET_ENABLED=1`，默认关闭。
- 页面内两步确认后才提交；按钮提交后立即禁用，服务端再使用 MySQL `GET_LOCK` 防止并发重复重置。
- 上游 POST 最多发送一次。响应丢失时仅查询实例当前凭据；未变化则失败关闭，不再次提交。
- 新凭据以现有 `IPIPD_CREDENTIAL_KEY` 和产品上下文 AES-256-GCM 加密；状态接口不返回明文。

## 上游契约

```text
POST /openapi/v2/static/instances/update-credentials
{"proxyIds":["<proxyId>"],"random":true}
```

成功响应要求恰好一个 `successList`，`proxyId` 匹配，且包含合法的 `newUsername` / `newPassword`。模块不接受部分成功、失败列表或身份不一致。

## 验收

- PHP 语法检查通过。
- 前端 DOM/API 测试 10/10 通过，包含确认、单次提交、状态刷新和新凭据显示。
- 模块 MySQL 测试 163/163 通过，包含归属、状态、响应丢失核对、密文替换、无重复交付行和上游请求契约。
- 隔离真实沙箱 Host #24 验收 14/14 通过：其他客户被拒绝；上游密码实际改变；本地密文更新且不含明文；新密码可读取；上游实例返回与本地相同的新凭据；交付/操作行数量未增加。
- 真实浏览器闭环通过：点击“重置账号密码”后显示页面内确认区，确认后状态变为“账号密码已重置并同步”，连接账号变化、重置时间更新，新凭据可显示；未使用可能被内置浏览器拦截的原生 `window.confirm`。
- 重置后只读状态核对通过：本地交付密文解密出的账号和密码均与上游实例当前值一致，核对过程未输出明文凭据。

## 部署

1. 更新 IPIPD 模块文件。
2. 确认已有 `IPIPD_CREDENTIAL_KEY` 和 `IPIPD_DELIVERY_READ_ENABLED=1`。
3. 测试通过后再设置 `IPIPD_CREDENTIAL_RESET_ENABLED=1`。
4. 不设置该门禁时，按钮保持禁用，后端返回 503，不会访问上游。
