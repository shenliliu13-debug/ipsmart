# IPIPD v0.3.47 发布说明

日期：2026-11-24

## 新增

- 增加每周新增线路自动检测与追加命令：
  `public/plugins/server/ipipd/cli/route_sync.php run`
- 只检查已经导入的城市线路商品，不扫描无关国家，不采购、不预留库存。
- 利润比例商品发现新线路后自动追加；固定价商品只在现有售价覆盖新线路成本时追加，否则标记为待调价。
- 后台“定时检测新增线路”区域显示上次执行、下次计划、新增数量、待处理数量、检查商品数和异常信息。
- 后台直接显示可复制的宝塔 Shell 脚本命令和设置步骤。
- 增加进程锁，重复触发不会并发修改同一商品。

## 宝塔计划任务

- 周期：每周日 03:00（Asia/Shanghai）
- 类型：Shell 脚本
- 脚本：使用后台显示的完整命令，或：

```bash
cd /www/wwwroot/你的站点目录
/www/server/php/你的PHP版本/bin/php public/plugins/server/ipipd/cli/route_sync.php run
```

- 服务器必须能直连 IPIPD。若网络受限，在命令前增加：

```bash
IPIPD_HTTP_PROXY=http://代理地址:端口 /www/server/php/你的PHP版本/bin/php public/plugins/server/ipipd/cli/route_sync.php run
```

不要在正式服务器照抄本地电脑的 `127.0.0.1:7890`。

## 状态说明

- `正常`：本次发现并追加了线路。
- `正常·无变化`：查询成功，没有新增线路。
- `异常·部分完成`：部分线路已追加，另有查询失败或固定价待调价线路。
- `异常`：本次没有完成，后台显示可读原因。
- `异常·任务中断`：任务记录长时间停留在执行中，应按宝塔日志排查。

资产文件名：`ipipd-0.3.47.zip`
