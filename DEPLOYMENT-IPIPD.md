# IPIPD 模块部署说明（IDCsmart 10.7.1）

本包包含两个 IDCsmart 插件目录：

- `public/plugins/server/ipipd`：IPIPD 服务模块，负责接口、目录导入、原生主机同步和只读异常检测。
- `public/plugins/addon/ipipd_manager`：后台入口插件，负责“IPIPD 上游管理”菜单。

当前版本为 `0.3.13` 开发预览版。新商品使用管理员确认的整组售价直接上架，价格展示和结算沿用 IDCsmart 原生商品能力；同一城市只创建一个商品，利润比例按每条线路自己的上游成本计算，付款前冻结所选线路的真实采购成本。采购、自动交付写入、续费写入和通知按独立运行开关控制。管理页会显示当前模块版本，支持直接加密保存 GitHub 私有仓库只读 Token，并采用卡片化资源管理界面。

## 部署前

1. 在宝塔对站点目录和 MySQL 做完整备份。
2. 确认 PHP 版本为 7.3（要求 PHP >=7.2.5 且 <7.5），并启用 `fileinfo`、`bcmath`、`openssl`。
3. 确认站点运行目录、伪静态和 IDCsmart 原有安装方式保持不变。

## 上传

将压缩包解压到 IDCsmart 站点根目录，保持以下路径（不要把 `ipipd` 目录直接放到 `public/` 外）：

```text
站点根目录/
└─ public/
   └─ plugins/
      ├─ server/ipipd/
      └─ addon/ipipd_manager/
```

不要覆盖 `app/`、`route/`、`config/` 或 IDCsmart 核心文件。上传后让文件属主和权限与站点其他 PHP 文件一致。

## 首次配置

1. 登录 IDCsmart 后台，进入“系统接口”，新增接口并选择 IPIPD 模块。
2. API 地址填写 IPIPD 官方环境地址；用户名填写 AppId；密码填写 AppSecret。密钥只保存到 IDCsmart 原生加密字段，不要写入插件文件。
3. 保存后点击原生“测试连接”。成功只表示鉴权成功，不表示有库存或可以采购。
4. 重新登录后台，在左侧“IPIPD 上游管理”进入目录页面。
5. 切换接口后页面会自动查询该接口的可售国家/城市摘要；选择国家/城市后再点击“查询并预览资源”。
6. 选择后台商品分组和客户中心栏目后导入。新商品使用上游 30 天价格直接上架；重复导入保留已有商品的名称、价格、分组和上下架状态。导入不会向上游采购。
7. 商品定价使用 IDCsmart 原生商品定价页面；插件目录页面不替代原生定价功能。

## GitHub 私有仓库一键升级

IPIPD 不使用 IDCsmart 官方应用市场，而是读取指定 GitHub 私有仓库的最新 Release。仓库默认是 `shenliliu13-debug/ipsmart`，Release 资产必须命名为 `ipipd-X.Y.Z.zip`，并且 GitHub API 能返回 SHA256 digest。

推荐直接在后台“IPIPD 上游管理 → IPIPD 模块升级”点击“配置key”，填写仅授权目标私有仓库且 `Contents` 权限为 `Read-only` 的 Token。Token 会使用站点唯一标识派生的密钥加密保存到 `runtime/ipipd-update/github-token.v1`，页面和接口只返回脱敏尾号，不写入源码、安装包或日志；后续可点击“更新key”替换或清除。

仍兼容在宝塔 PHP-FPM 运行环境中配置以下环境变量：

```text
IPIPD_UPDATE_GITHUB_REPO=shenliliu13-debug/ipsmart
IPIPD_UPDATE_GITHUB_TOKEN=你的只读Token
```

登录后台的“IPIPD 上游管理”，点击“检查更新”，确认版本后点击“升级模块”。升级器只处理 `public/plugins/server/ipipd` 和 `public/plugins/addon/ipipd_manager`，会在 `runtime/ipipd-update/backup-*` 保存升级前备份，不会覆盖 IDCsmart 核心、接口密码、订单、模块业务表或后台保存的加密 Token。升级成功后仅保留最近 3 份完整备份；当前升级的临时目录和 ZIP 无论成功失败都会清理，超过 7 天的历史失败临时文件会在后续升级或后台维护时清理。失败时先回滚两个插件目录，再清理本次临时文件，不裁剪历史备份。升级包必须经过 HTTPS、版本和 SHA256 校验；失败时不会标记为升级成功。

发布新版本时，在 GitHub 创建 Release 并上传符合命名规则的 ZIP。升级后如新增模块表，再点击页面原有的“初始化 / 补建模块表”；该操作只补建，不删除历史数据。

## 上游余额不足后的原生“开通”重试

付款后由履约任务第一次提交采购。如果 IPIPD 返回明确的失败订单（例如余额不足），后台产品详情可以点击 IDCsmart 原生“开通”重新尝试。模块只允许对 `failed_confirmed` 状态生成新的幂等请求号，并保留失败订单号审计；同一失败记录不能连续重复重试。

如果第一次请求超时、连接中断或只得到“处理中”，模块不会再次采购。此时使用产品详情的原生“拉取”查询已有上游订单；只有查到明确失败后才会出现可重试状态。充值上游余额后，再点击“开通”即可重新提交。

验证成功前，主机不会被标记为已开通，也不会写入 IP、端口或凭证。该流程通过模块钩子恢复待核实状态，不修改 IDCsmart 核心文件。

## 安全开关

以下是履约、采购、续费、恢复和通知能力开关；商品销售状态由 IDCsmart 原生商品设置控制：

```text
IPIPD_FULFILLMENT_ENABLED
IPIPD_PURCHASE_WRITES_ENABLED
IPIPD_RENEWAL_ENABLED
IPIPD_RENEWAL_WRITES_ENABLED
IPIPD_RECOVERY_ENABLED
IPIPD_NOTIFICATIONS_ENABLED
```

交付凭证如需启用，必须另外生成并备份 `IPIPD_CREDENTIAL_KEY`，不能把密钥提交到代码或压缩包中。正式销售前仍需完成生产站调度器、付款回调、失败重试、备份恢复和真实上游验收。

## 卸载

先停用相关隐藏商品并备份数据库，再通过 IDCsmart 原生插件管理卸载“IPIPD 上游管理”。卸载入口插件不会删除服务模块数据；不要手工删除 IPIPD 表或修改 IDCsmart 核心代码。
