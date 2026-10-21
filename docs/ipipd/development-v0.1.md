# IPIPD 对接扩展 v0.1：配置与商品导入

更新：2026-09-08。状态：第二阶段代码、本地 PHP 7.3.33 / MySQL 5.7.44 隔离模型联调及真实沙箱只读验证完成，尚未在真实 IDCsmart 测试站安装联调。**这是开发预览版，不是可销售的完整代理系统。**

## 已实现

- 独立 Server 模块入口：`public/plugins/server/ipipd/Ipipd.php`，显示名称“IPIPD 对接（开发预览，禁止销售）”。
- 复用系统接口配置和密码加密，不新建明文 API 密钥配置文件。URL 填 API 基础地址，username 填 AppId，password 填 AppSecret，hash 留空，upstream_use 关闭。
- HMAC-SHA256 只读客户端：账户查询、标签、业务类型、可下单地区。签名使用大写 GET、path（不含 query）、秒级时间戳、每请求新 UUID、空请求体。
- 地址仅允许 `https://api.ipipd.com` 与 `https://api-sandbox.ipipd.com`；开启证书校验，不跟随重定向，连接超时 5 秒、总超时 20 秒、响应上限 2 MiB，不自动重试。
- HTTP 200、`success=true`、`code=SUCCESS` 和符合预期的 data 均需满足。不会把上游原始报错、SQL 异常、AppSecret 或签名回显到页面。
- 国家/城市二选一、ISP 1/2、标签和可选业务类型查询；采用响应中的实际业务类型，排除停用或零库存资源。仅查询指定范围，不能称作拉取上游全部商品。
- 后台预览、勾选、编辑本地商品名称、选择普通二级商品分组。导入页不再录入价格；新导入商品固定使用 30 天原生周期，导入后仅在 IDCsmart 商品基本信息设置起售价，避免两套价格来源。
- 预览保存于服务端，有效 10 分钟，绑定管理员、接口和 URL/AppId 指纹；浏览器只能提交预览资源键，不能伪造地区参数。
- 每批最多 100 项；重复请求返回已记录结果；重复资源保留商品名称、原生售价、分组等人工设置。新导入商品默认隐藏、零库存、待定价。
- 以接口记录行锁串行化同一上游的导入，预览行锁防重复消费，映射唯一键防重复商品；正式实现使用 ThinkPHP 默认连接与 InnoDB 事务。
- 调用平台 `ProductModel::createProduct()`、`updateServer()`、`updateProduct()`、`setPriceCycle()`，保留原有商品初始化流程。仅额外通过模型将新商品的自然月标记设为 0。
- 新商品隐藏、库存控制开启且本地库存为 0、原生自动开通关闭、自动续费提前开关关闭；模块购物车计算、开通、续费等方法明确返回未开放。上游库存只作为快照保存在映射中。

## 未实现 / 未开放

- 支付后采购、持久化操作队列、订单/实例查询恢复、客户凭证交付。
- 正式续费账单与履约流程、库存定时刷新、回调、低余额提醒。
- 完整 IDCsmart 网站的后台鉴权、路由缓存、真实插件钩子、客户模板、Cron 与支付网关联调。沙箱 GET 签名及隔离 MySQL 中的真实商品模型事务已验证，不能替代网站端到端验收。
- 正式权限点及管理员角色授权。为防止“登录即获权限”，新模块路由在 CheckAdmin 之后进一步限制管理员 ID=1（本地源码标记的超级管理员）。其他后台账户暂不支持。
- 不提供任何假暂停、解除暂停或销毁成功。没有上游采购或续费写接口，测试也不会偷偷调用它们。

不要通过取消隐藏、修改库存或删除阻断方法来提前售卖。模块文件、接口关联及数据必须一起保留；原平台在缺少模块时存在默认成功行为，不能靠删除模块来安全停业。

## 文件结构

```text
public/plugins/server/ipipd/
  Ipipd.php                          模块元信息、安装入口、关闭的生命周期方法
  route.php                          仅后台路由
  lib/ApiClient.php                  只读签名客户端与传输边界
  lib/CatalogRules.php               查询、资源、名称和金额校验
  lib/CatalogRepository.php          持久化接口
  lib/CatalogService.php             预览、幂等导入、人工设置保护
  logic/Schema.php                   显式建表（不在 GET 中建表）
  logic/ServerProvider.php           平台接口凭据读取与解密
  logic/ThinkCatalogRepository.php   平台商品模型与事务适配
  controller/admin/CatalogController.php
  template/admin/catalog.html
  template/admin/catalog.css
  template/admin/catalog.js
```

没有修改 IDCsmart 核心文件或既有模块。已在本机专用 MySQL 测试库中调用模块建表与原生商品创建；没有创建测试站或任何现有业务库的表、商品。

## 测试站安装与使用步骤（尚未代为执行）

1. 准备与实际版本一致的隔离测试站，备份数据库与模块目录，确认 PHP、ThinkPHP、数据库版本。已使用便携 PHP 7.3.33 与 MySQL 5.7.44 做本地隔离测试；这不代表宝塔 Linux 环境、扩展、授权及站点插件组合已验证。
2. 将 `public/plugins/server/ipipd` 放到测试站相同目录。`tools` 和开发文档不放到 Web 可访问目录。按照站点既有流程刷新模块/路由缓存；不要盲目清空全站缓存或改生产配置。
3. 使用超级管理员，在系统“接口管理”新增接口，模块选择 IPIPD；填写官方 API 基础地址、AppId 和 AppSecret，启用接口，关闭“上下游专用”。凭据由操作者自行填写，不需要发在聊天中。
4. 第一次新增该模块接口时，原生 `afterCreateFirstServer` 调用建表。SQL 使用当前连接表前缀，仅执行 `CREATE TABLE IF NOT EXISTS`。如果首次执行中断，页面的“初始化 / 补建模块表”可补建缺失表，但不会修复错误字段结构。
5. 在接口管理中手动点“测试连接”。这里只查账户，不采购；鉴权成功也不代表库存足够、余额足够或账户可下单。
6. 新增一个隐藏的普通商品作为管理入口，关联刚才的 IPIPD 接口并关闭原生自动开通，然后打开其模块配置页。当前不是独立左侧菜单；导入界面复用商品模块配置位置。
7. 选择上游和普通二级商品分组，查询资源后编辑本地商品名称并确认导入。新商品另行创建，入口商品不会被覆盖或当作一个资源使用。
8. 在商品列表打开对应商品的原生基本信息，设置起售价；周期应保持为 30 天，核对隐藏状态、接口关联和映射。重复导入应显示“保留已有商品”。

如果要换上游账户或生产/沙箱环境，应新增接口，不要改用已导入商品的接口身份。旋转同一 AppId 的 AppSecret 不改变身份指纹，但仍须重新测试连接。

## 后台接口

以下均位于 `/{后台目录}/v1/ipipd`，需要原生后台 Bearer Token 及超级管理员权限。开发者不应通过日志或示例保存真实令牌。

| 方法 | 相对路径 | 功能 |
| --- | --- | --- |
| GET | `/options` | 仅返回已启用 IPIPD 接口的 ID/名称/地址、普通二级分组和本地币种，不返回凭据 |
| POST | `/initialize` | 显式补建缺失模块表 |
| GET | `/server/{id}/dictionaries` | 查询标签及业务类型 |
| POST | `/server/{id}/preview` | 按查询条件读取上游资源，保存预览 |
| POST | `/server/{id}/import` | 根据预览令牌、分组和选中项导入 |

本模块未使用会反射 Origin 的 ParamFilter 中间件，也未开启跨域访问；继续使用 CheckAdmin 验证平台登录。部署端若存在全局 CORS/代理规则，仍需单独检查。

## 数据和事务说明

新增表（示例前缀 `idcsmart_`）：

- `idcsmart_module_ipipd_source`：接口到上游身份指纹的绑定。
- `idcsmart_module_ipipd_preview`：预览令牌哈希、资源快照、过期时间、已导入结果；不存 API 凭据。
- `idcsmart_module_ipipd_product`：资源唯一键、本地商品 ID、采购参数和库存快照；旧版本 `prices` 字段仅为兼容历史映射，新购/续费优先读取 IDCsmart 原生商品价格与周期。

删除最后一个接口时不自动删表。映射对应商品若被删除或换接口，导入会报错等待人工核实，不自动创建替代商品。当前未实现自动清理预览记录；测试结束后应按明确保留策略处理，不长期高频查询积累数据。

导入最外层事务包含平台模型的嵌套事务。已在 PHP 7.3.33 / MySQL 5.7.44 上执行原生模型，验证第二个商品编辑后抛错会一起回滚商品、通知关联、映射及预览消费；两个独立 PHP 进程重复导入也只创建一份商品。**尚未验证真实站点其他插件的完整原子性**：日志、缓存、插件钩子可能产生事务外副作用，整站失败恢复仍须另行验收。

## 本地验证

```powershell
php tools/ipipd-validation/module-tests.php
php tools/ipipd-validation/run.php
node --check public/plugins/server/ipipd/template/admin/catalog.js
```

- 新模块自动化：30 项通过，0 失败。实际执行新模块 PHP 类，HTTP 为模拟传输，商品仓库为内存替身。
- 前一阶段回归：26 项源码方法/操作原型检查，需与本次最终记录一起查看。
- 浏览器模拟页面：已检查页面布局、空条件校验、资源与库存显示、选中资源及编辑本地名称、确认后显示“已创建隐藏商品”、变更查询条件清除预览并禁用导入；价格输入已从导入页移除。
- 浏览器使用本地 Node 模拟接口，没有使用真实站点登录、API 密钥、商品或数据库。模拟 UI 的成功文字仅证明前端处理流程，不证明平台已建商品。
- PHP 语法检查及 JS 语法检查已执行。完整输出见 [module-test-results.txt](D:/PR/docs/ipipd/module-test-results.txt)。
- 2026-09-08 补测：PHP 7.3.33 下 30 项模块 + 26 项原生方法/原型 + 12 项 MySQL 隔离集成全部通过；真实沙箱四项 GET 均 HTTP 200 / SUCCESS。最新范围、限制和运行时记录见 [本地联调报告](D:/PR/docs/ipipd/local-integration-2026-09-08.md)，完整回归输出见 [local-test-results-2026-09-08.txt](D:/PR/docs/ipipd/local-test-results-2026-09-08.txt)。

## 下一阶段

实现付款后采购、操作记录、唯一认领、超时查单恢复及客户交付，再做专用续费。沿用 [需求基线](D:/PR/docs/ipipd/requirements-v1.md) 和 [架构验证报告](D:/PR/docs/ipipd/validation-report.md)，不将本开发预览版直接用于收款售卖。
