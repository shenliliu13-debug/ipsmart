# IPIPD 接入前验证

2026-12-14 批量购买按线路库存：移除固定 20 件上限，数量改为正整数并以所选线路最近一次有效库存为实际上限；库存 999 可购买 999 台，库存 19 购买 20 台在付款前整单拒绝。付款后即时履约最多处理 10 台，其余保留为持久任务并由定时任务继续。真实 MySQL 5.7 购物车/采购 208/208、模块 63/63、原生契约 26/26、手动安装 9/9、手动更新 UI 7/7 通过。

2026-12-09 公开仓库免 Token 在线更新：`v0.3.55` 的 GitHub Release 检查与资产下载均先匿名请求；只有匿名访问私有 Release 失败时才用服务器原先保存的 Token 重试，失效旧 Token 不会挡住公开仓库。后台“模块升级”不再展示 Token 配置入口，保留 SHA256、资产地址、版本一致性、目录范围与 PHP 语法校验。手动更新 UI 7/7、手动安装 9/9、本地后台真实上传 6/6、真实匿名 Release 查询、真实匿名资产下载及摘要校验、浏览器无 Token“检查更新”通过。已安装的 `v0.3.54` 仍运行旧逻辑，首次升级 `v0.3.55` 需要填写一次旧 Token 或手动上传 ZIP。

2026-12-01 库存同步状态表自初始化：管理员未配置宝塔或原生 Cron 时，直接点击“立即同步库存”也会创建共享状态表并持久化本次同步结果；此前状态写入被静默忽略，页面会一直停留在“等待模块状态表初始化”。`stock-sync-tests.php` 现为 9/9、真实 HTTP 库存同步 10/10，并保留状态表初始化不阻断实际库存刷新的边界。

2026-12-01 客户商品列表库存显示：使用 `product_left_join_append` 只在客户商品列表把正数 IPIPD 本地库存映射为原生库存展示，不修改数据库 `stock_control` 或 `sync_stock`；库存为 0 时隐藏库存数字但不禁用购买入口。`stock-sync-tests.php` 现为 8/8，并通过真实本地 `/console/v1/product` 验证正库存显示、零库存不受限及测试数据恢复。

2026-12-01 商品列表性能修复：移除客户商品列表的同步上游库存 Hook，分类列表只读取本地库存；继续使用 IDCsmart 原生 `five_minute_cron` 定期同步，单商品配置页和购物车仍执行针对性库存校验。后台新增“库存同步”状态卡和管理员手动同步入口，显示上次执行、下次建议、检查商品、更新数量和失败数量。新增 `stock-sync-tests.php` 6/6，管理页布局补充库存卡结构断言。

2026-12-01 可搜索地区下拉框：资源中心的国家/地区和城市改成既可点击选择、也可直接输入关键字过滤的下拉框，支持方向键、回车和 Esc；原有国家与城市联动、700 毫秒自动查询、单城市商品组及导入校验不变。新增目录 UI C21E；目录 UI 63/63。

2026-11-25 自动全线路查询：资源中心 ISP 类型和渠道标签默认全部，选择国家或城市后等待 700 毫秒自动查询；连续切换会取消旧计时，组合查询每批最多并行 2 个，并显示查询进度。城市商品组、线路身份和采购成本规则不变。新增目录 UI C21A–C21D；目录 UI 62/62、模块 63/63、客户 UI 16/16、到期检测 UI 6/6、手动更新 UI 6/6、目录摘要 10/10、手动安装 9/9、定时线路 10/10、管理页布局 7/7。真实本地安装和浏览器自动查询将在发布验收中执行。

2026-11-24 模块独立线路定时任务：新增独立 CLI `route_sync.php run`、单行任务状态表、进程锁和后台状态卡片，不依赖 IDCsmart 原生 `think cron`。后台按当前部署的真实绝对路径生成一条完整 PHP 命令，宝塔每 7 天执行一次；只扫描已导入城市商品，利润比例线路自动追加，固定价线路成本超过当前售价时改记“待调价”，不修改原生商品价格。后台显示正常、无变化、部分完成、失败、任务中断、任务超期、上次执行、下次计划、新增数量、待处理数量、检查商品数和完整宝塔命令。新增 `route-sync-tests.php` 10/10、真实本地 `route-sync-web-tests.php` 10/10；管理页布局 7/7、模块 63/63、目录 UI 58/58、客户 UI 16/16、到期检测 UI 6/6、目录摘要 10/10、手动安装 9/9、手动安装 UI 6/6，PHP 7.3 语法 63 个服务端文件通过。真实本地 CLI 已执行且后台状态接口通过管理员鉴权。

2026-11-24 已有商品新增线路手动检测：资源查询增加独立的“检测新增线路”入口，只有管理员点击时才请求上游；检测只展示已导入且有上游新增线路的商品，支持逐条添加和一次添加全部可添加线路，不增加后台定时扫描或自动追加。添加接口只接受服务端预览中的稳定线路标识，并使用独立幂等操作记录；伪造、过期、跨管理员、重复、缺少可信价格以及固定价低于新线路成本的请求均拒绝，事务失败不修改原映射。新增模块 M50–M55 与目录 UI C44–C48。

2026-11-24 已有商品新增线路价格修复：修正已有城市商品在读取预览时混入上游后来新增、但没有本地冻结成本的线路，前端改为仅跳过无法确认价格的单条线路而不终止整次汇总。新增模块 M42A 与目录 UI C43 回归；目录 UI 53/53、模块 57/57 通过，并已用真实生产接口的四种线路组合完成只读验证。

2026-11-21 手动 ZIP 安装与更新：后台“模块升级”下方新增仅超级管理员可用的 ZIP 上传入口，支持同版本修复、升级前备份、失败回滚、模板缓存与 OPcache 清理。上传包限定两个模块目录，检查双目录版本一致、禁止降级、路径穿越、符号链接、解压体积超限和 PHP 语法错误。新增 `manual-update-tests.php` 9/9、`manual-update-ui-tests.js` 5/5、`manual-update-web-tests.php` 6/6。

2026-11-19 升级器保留策略：新增 `update-retention-tests.php`，验证升级成功后只保留最近 3 份完整备份，非法或无关名称不删除，超过 7 天的 `stage-*` / `package-*.zip` 才清理，近期临时文件不清理，v0.3.13 后台首次加载的幂等维护入口会收敛旧版遗留。5/5 通过；模块 52/52、后台目录 UI 45/45、客户 UI 11/11、MySQL 采购/购物车/续费/交付 169/169 通过。

2026-11-18 客户购买页价格恢复：客户页删除“购买代理实例”和重复 IP 类型展示，按钮改为“加入购物车”，并在配置下方实时显示 IDCsmart 原生最终价格与周期。客户端 UI 用例同步断言页面文案、动态价格和加入购物车载荷。

2026-11-08 客户页面文案整理：客户侧不再显示供应来源、内部采购、扣费或配置门禁说明；客户 UI 10/10、PHP 语法检查通过。

2026-11-08 销售流程调整：移除独立销售开关，新资源导入直接上架并使用上游 30 天价格；客户购买页可正常报价和加入原生购物车。模块 42/42、采购/交付/续费回归 163/163、客户 UI 10/10 通过。

2026-10-30 客户 IP 类型选择与连接凭据重置：真实沙箱客户页显示广播 IP 与原生 IP 两个可用卡片；选择值进入服务端报价和新购快照。连接凭据重置已通过真实浏览器页面内确认闭环，本地密文与上游当前凭据一致。客户 UI 10/10、模块 42/42、原生回归 26/26、MySQL 5.7 14/14、采购/交付/续费回归 163/163 通过。

2026-10-29 客户购买页线路/网段改为可见单选卡片，并展示服务端上游地区和 IP 类型，保留随机分配、库存展示、报价和服务端校验；新增 UI 用例确认资源信息、所有线路和网段均渲染。客户 UI 回归现为 9/9。

2026-10-28 上游价格导入：新资源预览由服务端线路目录带入 `upstream_price` 与 `currency`，首次导入写入原生起售价和 30 天周期；浏览器价格、人工改价与重复导入覆盖均有防回归用例。模块 42 项、MySQL 5.7 原生模型 14 项、原生回归 26 项、导入 UI 39 项、客户 UI 8 项、客户栏目 HTTP 26 项，以及已安装站点关闭门禁 24 项、购物车/支付门禁 36 项全部通过。`catalog-price-live.php` 另以真实沙箱只读查询确认洛杉矶 `tiktok / 原生 / NONE` 的上游价 `CNY 100.00` 进入预览，未创建商品、采购或交付记录。

2026-09-21 管理页以“上下游到期时间异常检测”替换独立手动续费列表，内部续费记录及原生账单不变。手动开始、逐台只读查询、60秒缓存、异常才列出；同时检测两边时间一致但客户已付未续的情况。135 项隔离 PHP、5 项检测 UI、5 项原续费 UI、36 项模块及18项真实本地 HTTP/沙箱检查通过，现有 Host19/21/22 时间一致，13张业务表未变。详见 `docs/ipipd/expiry-monitor-2026-09-21.md`。不包含常驻扫描或浏览器视觉验收。

2026-09-21 IPIPD 新购独立调度隔离验收通过：限时定时器15轮启动独立PHP进程；省略付款回调仍补队列，模拟上游接受后进程退出及响应丢失均查单恢复，4笔已付夹具仅4次提交；冲突结果进入后台待核实，未付夹具不采购。连续3轮终态验证通过、进程退出，主站无真实采购或常驻调度变更。见 `docs/ipipd/module-scheduler-acceptance-2026-09-21.md`；生产CLI入口/宝塔计划任务尚未安装。

2026-09-21 新购缺省规则修复完成：新快照冻结 `ipipd-purchase-manual-defaults-20260921`，只兼容缺少autoRenew，不放行明确异常；旧快照不改写。新增 `purchase-field-policy-cases.php` 25项，隔离采购/交付/续费121项通过。`city-purchase-acceptance.ps1 -Automatic` 使用独立客户6，完成订单23/Host22/上游SO2026092111340101176，正常worker交付，人工恢复0次；最终33项HTTP/状态检查通过。定向worker不是持续调度，主站销售门禁仍关闭。详见 `docs/ipipd/purchase-field-policy-2026-09-21.md`。

2026-09-21 纽约测试已完成本笔交付：客户5、本地订单22/Host21、上游SO2026092111202601172；20元本地测试余额扣款一次、采购提交一次，重复支付与回调不重复扣款。因上游缺少autoRenew，经既有沙箱审计恢复一次后Active/delivered，不能标作全自动交付通过。最终27项原生HTTP/状态检查通过；脚本新增只读Lookup及固定该订单的Recover，Verify临时开启支付门禁后验证原生已付保护并及时关闭进程。详见 `docs/ipipd/nyc-purchase-acceptance-2026-09-21.md`。以下9月18日接口阻断为历史记录。

2026-09-18 地区目录新购验收：原生 HTTP 单次美国查询和纽约商品 #8 保留导入/重放通过；153 项 UI/模块/隔离采购回归通过。新购在付款前沙箱 `/openapi/v2/account` HTTP 404 阻断，未新增客户/订单或扣款，不得宣称真实新购交付通过。新增 `city-purchase-acceptance.ps1`（Inspect/Catalog/Prepare/Step/Verify），固定本地数据库、沙箱接口及独立测试客户，临时写进程退出即关闭。恢复接口后需先 Inspect 再续接，不能重置未知采购。详见 `docs/ipipd/city-purchase-acceptance-2026-09-18.md`。

2026-09-16 原生定时任务隔离验收：完整 CLI 入口通过副本验证，覆盖漏付款回调、上游接受后进程退出、跨进程查单恢复与重复调度；模拟上游不产生真实扣款。主站整站任务存在其他供应商同步及 4 个到期产品的处理风险，尚未启用。详见 [原生调度报告](D:/PR/docs/ipipd/native-cron-acceptance-2026-09-16.md)。

2026-09-16：依据用户提供的上游字段语义，新增版本化续费默认规则；96 项隔离回归通过。`sandbox-renewal.ps1` 定向完成 Host #19 的真实沙箱 30 天续费：原生账单 #21、上游续费 `SO2026091612431200001`、提交 1 次，有效期同步至 2026-11-08 09:53。主站收款门禁仍关闭，临时测试进程已停止。见 [真实续费报告](D:/PR/docs/ipipd/manual-renewal-2026-09-16.md)。

2026-09-15 手动续费：采购/原生账单/续费隔离用例合计 95 项通过（模拟上游），续费页面 5 项、已安装本地 HTTP 15 项通过。`renewal-local-preflight.php` 只读检查证实 #19 的 autoRenew/ispType 缺失，因此真实扣款续费尚未验收；`local-web.ps1 -Action Renewal` 只开启报价/记录，绝不打开续费写门禁。见 [手动续费阶段报告](D:/PR/docs/ipipd/manual-renewal-2026-09-15.md)。

2026-09-11 原生标识更新：IPIPD 首次取得上游订单号时填入 host.name，保留原生编辑行为，不改核心；Host #19 已补同步并移除模块内重复输入框。采购回归 76 项通过。见 [原生标识验收](D:/PR/docs/ipipd/native-identifier-2026-09-11.md)。

2026-09-11 最新：已有沙箱订单 #19 已按审计化的单次沙箱例外完成交付，Active / delivered，采购提交仍为 1。主站使用 `local-web.ps1 -Action Delivery` 仅开放交付读取，购买保持关闭；`delivery-main-tests.php` 17 项通过，采购隔离测试 70 项通过。自动续费缺失仍为未知，不能推定正式环境可用。见 [已有订单交付验收](D:/PR/docs/ipipd/existing-order-delivery-2026-09-11.md)。下文 Pending / 未交付描述属于历史阶段；旧可见性检查运行时加 `--delivered`。

2026-09-10 客户栏目修复：导入必须选择 client_menu_id；已有商品可补关联到原生跨模块栏目。本地 #2400“IPIPD 代理”已在浏览器实测显示 Host #19。`client-menu-web-tests.php` 25 项通过，完整模块/隔离回归现为 131 项；既有整站 20/32 项重跑通过。见 [栏目关联验收](D:/PR/docs/ipipd/client-menu-2026-09-10.md)。

客户中心修复：`local-web.ps1` 启动专用 33571 MySQL 时仅去掉 ONLY_FULL_GROUP_BY，保留其他已核实 SQL 模式。已实际重启并验证产品列表、详情恢复；`customer-visibility-check.php` 增加 12 项真实本地 HTTP 断言，失败返回非零。见 [修复记录](D:/PR/docs/ipipd/customer-visibility-fixed-2026-09-09.md)。

后台订单追踪更新：已在客户产品详情模块区显示本地订单与 IPIPD 上游订单关联，可复制订单号；不发起上游请求。新增 `admin-order-info-tests.php`（7 项）和 `admin-order-info-web-tests.ps1`（4 项真实本地 HTTP）均通过，见 [后台订单关联记录](D:/PR/docs/ipipd/admin-order-linkage-2026-09-09.md)。

最新进展（真实采购）：`sandbox-purchase.ps1` 已用原生购物车/余额支付完成本地订单 #19，并只提交 1 次沙箱采购。上游订单已完成，但两种查询均缺少 autoRenew，本地保持 manual_review/Pending，不开放凭证。新增 7 项回归后总计 128 项通过。**本阶段尚未完成自动交付验收**。检查方法、写入边界与待上游确认内容见 [真实沙箱采购报告](D:/PR/docs/ipipd/sandbox-purchase-2026-09-09.md)。此前“没有采购”的记录仅指对应历史阶段。

同日后续：`web-sandbox-catalog.php` 已用**安装站点保存的真实测试凭据**完成沙箱账户/字典/库存 GET，并通过原生 HTTP 导入商品 #7/#8。脚本默认不能运行，需 `IPIPD_TEST_WEB_SANDBOX=1`；只访问固定本地站点和沙箱，绝无采购入口。详见 [真实目录与导入报告](D:/PR/docs/ipipd/web-sandbox-catalog-2026-09-09.md)。不要将真实凭据写入脚本。

2026-09-09 更新：已在独立目录完成 IDCsmart 10.7.1 整站安装及 32 项真实 HTTP 检查，原有 121 项回归重跑通过。`local-web.ps1 -Action Start/Test/Stop` 管理本地站点；`web-installed-tests.php` 使用真实登录、路由、原生商品导入和购物车，模拟库存/余额，真实采购始终关闭。安装脚本 `install-local-site.php` 只适用于首次新库安装，不能对已安装站点重复执行。详见 [整站安装报告](D:/PR/docs/ipipd/installed-web-2026-09-09.md)。以下各脚本的隔离边界仍然有效。

在 D:/PR 运行 `php tools/ipipd-validation/run.php`。当前测试需要 PHP CLI、tokenizer、PDO SQLite 和 proc_open；已在 PHP 7.3.33 与 PHP 8.3.30 运行。

- `native-contracts.php`：提取并执行当前 IDCsmart 原源码方法；仅使用内存依赖替身，不加载应用和配置。
- `operation-prototype.php`：用于检验设计的 SQLite/模拟上游原型，不是可安装模块。
- `claim-worker.php`：双进程原子认领实验的子进程。
- `run.php`：统一断言、核心源码 SHA-256 完整性检查；失败退出码为 1。

以上四个脚本不联网，不使用支付/API 密钥或 IDCsmart 数据库。双进程用例创建独立系统临时 SQLite 文件，正常结束后清理。所有验证脚本应保留在非 Web 公开目录，不部署到 public。

## 新模块及隔离联调

- `scheduler-acceptance.ps1` / `scheduler-fixture.php` / `scheduler-boundary.php`：限时 IPIPD 新购独立调度验收。每次创建新隔离 MySQL 库，只调用实际 `PurchaseRuntime::cron()`，不调用全站 cron，也不用手动 `step` 替代调度。所有已付夹具均省略付款回调，验证自动补队列；模拟上游提交后退出73、丢响应与矛盾结果，按真实时间等待租约并跨进程恢复。最多20轮、每轮间隔10秒，连续3轮终态验证后退出，不注册系统常驻任务。网络函数禁用，只有上游传输和后台身份/JSON渲染使用夹具替身；不读取真实站点配置/密钥，不扣真实沙箱余额。独立库保留，临时夹具加密密钥仅在运行进程环境中存在。

- `stock-sync-tests.php`：商品列表性能修复回归，验证列表不再同步上游、库存状态持久化行、正常/中断/超期/部分完成状态以及后台接口和状态卡。
- `stock-sync-web-tests.php`：仅在显式设置 `IPIPD_TEST_STOCK_SYNC_WEB=1` 时运行；使用本地站点管理员身份读取库存同步状态并执行一次库存同步，不访问正式站。
- `module-tests.php`：实际模块类，模拟 HTTP 与内存仓库，42 项检查（含上游地区名称、价格与线路校验、跨预览合并、过期/归属和重复导入保护）。
- `catalog-ui-tests.js`：共享目录界面的 DOM/API 夹具，21 项检查；包含删除业务类型控件、不展开业务类型、保留上游实际业务代码用于过期核实、仅从有效库存生成地区选项、刷新失败与库存耗尽时清理旧选项；不访问网络。
- `catalog-city-live.php`：显式只读沙箱检查（`IPIPD_CITY_CATALOG_CHECK=1`）；读取接口 7 已保存凭据但不输出，查询一次美国/原生/普通库存，不传业务类型，打印城市及实际业务代码；不写入预览或业务表、不采购。
- `catalog-price-live.php`：显式只读沙箱检查（`IPIPD_CATALOG_PRICE_CHECK=1`）；从固定沙箱接口中寻找一个尚未映射的库存资源，确认服务端预览包含正数上游价格和三位币种，并断言商品、采购、交付记录均未新增。只访问 `api-sandbox.ipipd.com`，不打印凭据、不导入、不采购。
- `catalog-discovery-live.php`：显式设置 `IPIPD_CATALOG_DISCOVERY_CHECK=1` 后，只读访问固定本地站点保存的 #7 沙箱接口；输出地区/分类摘要与两组库存样例，不导入商品、不采购、不打印密钥。
- `sandbox-readonly.php`：显式真实联网；仅允许 IPIPD 沙箱的账户、标签、业务类型和库存 GET。通过临时进程环境变量 `IPIPD_SANDBOX_APP_ID` / `IPIPD_SANDBOX_APP_SECRET` 提供凭据，运行后清除，不写入源文件。输出不含原始响应、签名、账户资料或密钥。
- `mysql-integration.php`：真实 MySQL 5.7、当前工作区 ThinkPHP ORM 与原生商品模型，14 项检查；HTTP、配置、缓存、审计和外围插件 hook 是替身。没有启动完整 IDCsmart 网站，也没有加载 app/common.php 或站点配置。
- `purchase-tests.php` / `purchase-integration-cases.php` / `cart-integration-cases.php`：采购、交付、续费及原生购物车回归现为 163 项真实 MySQL 检查；覆盖失败回滚、总额校验、付款前拦截、异常恢复和连接凭据重置，含双进程非幂等模拟上游，不联网。`native-purchase-fixtures.php` 与 `native-cart-fixtures.php` 只替换鉴权上下文、配置、Cookie、外发、外围钩子等依赖。F21/F22 运行真实付款方法，F22 接真实 ThinkPHP Event，F24–F26 接真实队列，G 系列执行真实 CartModel/ModuleLogic/OrderTmpModel；不执行支付网关或扣款。仍需 `IPIPD_LOCAL_MYSQL_TEST=1` 与独立 33571 实例；随机测试库保留，临时加密密钥和门禁退出时清除。
- `plugin-version-sync-tests.php`：使用独立 MySQL 5.7 库验证模块升级后两个 `plugin` 登记同步、历史登记修复、事务回滚、目录恢复、同版本安装、缺失登记保护和无关插件不变；不联网、不采购。需显式设置 `IPIPD_LOCAL_MYSQL_TEST=1`。
- `client-ui-tests.js`：Node 内置 VM/模拟 DOM 执行实际客户 JS，10 项测试，覆盖地区/IP 类型展示、线路和网段卡片、报价、加入购物车、失败保护及连接凭据重置确认；无网络、无浏览器存储、无第三方依赖。运行 `node tools/ipipd-validation/client-ui-tests.js`。
- `ui-preview-server.js`：只绑定回环地址的本地模拟 UI，`/` 是导入页，`/delivery` 是交付页，`/order` 是周期选择页。仅白名单模块资源和模拟 API，不启动 IDCsmart、不接真实上游。测试结束关闭进程。

MySQL 脚本必须显式设置 `IPIPD_LOCAL_MYSQL_TEST=1`，只能连接本机 `127.0.0.1:33571` 的专用 5.7 实例，使用无业务权限的 `ipipd_fixture` 测试账户。固定密码仅用于这个隔离 fixture，不是上游密钥或网站数据库密码。该账户仅有 `ipipd_validation_*` 数据库权限及关闭该测试实例的权限。每次创建随机后缀新数据库，从安装 SQL 只提取指定表的 CREATE TABLE（目录测试 9 表，采购测试 8 表及购物车阶段追加 6 表），不执行原始 DROP 或种子数据。故障注入只在隔离库创建临时触发器并在 finally 移除；测试库保留以便复核。不要修改脚本去连接现有业务库。

本机便携运行时位于 `D:/ipipd-local-validation-runtime/`，未替换 Laragon、修改系统 PATH 或注册服务。PHP 命令示例：

```powershell
& 'D:/ipipd-local-validation-runtime/php73/php.exe' tools/ipipd-validation/module-tests.php
& 'D:/ipipd-local-validation-runtime/php73/php.exe' tools/ipipd-validation/run.php
$env:IPIPD_LOCAL_MYSQL_TEST='1'
try { & 'D:/ipipd-local-validation-runtime/php73/php.exe' tools/ipipd-validation/mysql-integration.php }
finally { Remove-Item Env:IPIPD_LOCAL_MYSQL_TEST -ErrorAction SilentlyContinue }
```

数据库测试需先按 [本地联调报告](D:/PR/docs/ipipd/local-integration-2026-09-08.md) 启动专用实例。完成验证后应关闭实例，不要长期开放旧版本数据库。MySQL 双进程用例验证相同令牌和不同令牌的重复资源导入，不能据此声称真实采购 exactly-once。

原源码行为测试中的 PASS 可以表示“成功复现风险”，不是系统已修复。原型成功不等于真实框架/MySQL/API 联调成功，也不保证外部系统 exactly-once。完整结论见 [验证报告](D:/PR/docs/ipipd/validation-report.md)。
