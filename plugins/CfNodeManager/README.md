# Cloudflare 多账号节点管理（cf_node_manager）

Xboard 功能插件：管理多个 Cloudflare 账号与域名节点，自动部署 `cmliu/edgetunnel` 多用户 Worker（VLESS/WS/TLS），并同步为 Xboard VLESS 节点、权限组、订阅和流量/在线统计链路。

## 绑定关系

每条记录严格对应：

- 1 个 Cloudflare 账号（`cf_accounts`，`cf_account_id` 唯一）
- 1 个已接入该账号的域名 Zone
- 1 个主机名 / Worker Custom Domain
- 1 个 Cloudflare KV Namespace、1 个 Worker 脚本、1 个 SQLite Durable Object 汇总器（v5）、1 个 Cron 心跳（默认每 3 分钟）
- 1 个 Xboard `v2_server` VLESS 节点

同一 Cloudflare 账号不能重复添加第二条记录；同一主机名、同一 Zone 主机名也不允许冲突。

## 本项目接入说明

基于 `shmily2-1/xboard-cf-jd` 2.1.4（`a2d54b5`）。使用本项目的管理端入口和独立部署队列，无需覆盖 `ServerService.php` 或后台模板。

1. 在插件管理中启用「Cloudflare 多账号节点管理」，刷新后台，打开「CF 账号与节点」。
2. 首次部署前在「通信设置」填写 Worker 能访问的面板根地址，不含后台路径。默认示例地址不能用于部署。面板通讯密钥须已配置。
3. 部署由 `cf_deploy` 连接的 `cf_deploy` 队列执行。Windows 守护包含专用进程，`php artisan xboard:windows-test` 可验证。普通订单队列不执行 CF 部署。
4. 原生列表可切换显示状态、排序、重置流量。CF 托管节点可在「节点管理 → 编辑节点地址」单独填写 CDN 域名或 IP，不带协议、端口或路径。更新订阅后生效；WS Host、WS 路径和 SNI 仍沿用插件服务配置。编辑插件、切换状态或重新部署不会覆盖连接地址。要恢复直连，点击「填入原服务域名」再保存。其他设置与删除通过插件页面操作；混合批量删除遇到 CF 节点会整批取消。停用插件不会删除远程资源，停用期间消费的部署任务会跳过，重新启用后请按需重试。
5. `php tests/Regression/cf-node-manager.php` 使用内存数据库与模拟请求，不创建真实云资源。

## 管理页面

### 完整版自定义页面（v2.1.4）

独立页面路由：`/{secure_path}/cf-node-manager`（默认 `/<后台路径>/cf-node-manager`）。页面包含：

- 顶部统计卡片：节点记录、已部署、失败、在线节点、在线人数/连接、累计流量
- 搜索与节点表格：账号、Zone/主机名、Worker、部署状态/步骤、Xboard 节点、在线状态、流量、最近错误
- 新增/编辑弹窗：字段与原生表单一致，Token 输入后加密保存、不回显
- 行内操作：查看实时部署日志、重新部署、启用/停用、编辑、删除
- 批量操作：「全部重新部署（同步最新模板）」「同步 Xboard Token」（读取当前 `server_token` 重新上传所有 Worker）
- 通信设置弹窗：在页面直接填写或修改 Xboard 面板根地址（`xb_base`，支持 frp/内网穿透后的公网根地址）、授权缓存、在线心跳、Cron 和流量上报间隔，并可勾选保存后自动重新部署全部节点
- 每 3 秒自动刷新记录、统计与打开中的日志

页面是独立的无构建 HTML/CSS/JS，读取 Xboard 管理后台同源 localStorage 中的管理员 Token 调用插件 API；API 全部经过 Xboard `admin` 中间件校验。

### 原生 CRUD 降级页面

- 侧边栏菜单路径：`/plugins/cf_node_manager/manager`
- 由原生 `admin_crud` 通用组件渲染，支持列表/新增/编辑/删除；编辑时可勾选「保存后立即重新部署 Worker」重试
- 没有完整版的统计卡片、实时日志面板、批量操作按钮

## Cloudflare API Token 建议权限

建议单独创建窄权限 Token（短有效期）：

- Account → Workers Scripts: Edit
- Account → Workers KV Storage: Edit
- Account → Account Settings: Read（或可读取 Token 所属账号的权限）
- Zone → Zone: Read
- Zone → Workers Routes: Edit（若使用 Workers Domains 自定义域绑定，需要区域级 Workers 路由/自定义域写权限）

不要使用账号密码或 Global API Key。Token 保存时用 Laravel `APP_KEY` 对称加密写入插件表，列表接口和表单编辑场景不返回明文。

## 创建节点字段

- **Cloudflare 账号别名**：后台显示用
- **Cloudflare API Token**：创建必填；编辑时留空表示保持不变
- **Cloudflare Account ID（可选）**：Token 可访问多个账号时填写；留空则自动解析唯一账号
- **Cloudflare 域名（Zone）**：需已接入对应账号并 active；创建后不可改
- **节点主机名**：Zone 下主机名（子域或根域）；绑定 Worker Custom Domain；创建后不可改
- **Xboard 节点名称**、**权限组 ID**（逗号分隔）
- **启用节点**：关闭则 Xboard 节点 `enabled=0/show=0`，不进入用户订阅
- **保存后立即重新部署 Worker**：编辑时用于失败重试、模板刷新

保存后接口先做同步预检（Token 校验、账号解析、Zone 校验、本地冲突检查），通过后创建本地记录并投递 `DeployCfNodeJob` 队列任务。

## 部署步骤与失败处理

队列任务按顺序执行：

0. 检查并自动初始化 Cloudflare 账号的 `workers.dev` 子域（新账号未初始化时 `schedules` 接口会返回 10063）
1. 创建 Xboard `v2_server` VLESS 节点（初始禁用）
2. 创建（或复用）Cloudflare KV Namespace
3. 上传 Worker 脚本（含 `XB_METER`、`KV`、`MODE=multi`、`XB_BASE`、`XB_NODE_ID`、`XB_AUTH_TTL`、`XB_AUTH_STALE_MAX`、`XB_STATUS_INTERVAL`、`XB_TRAFFIC_FLUSH_INTERVAL`、`XB_TOKEN`、`ADMIN`）
3.1 启用 Worker 的 `workers.dev` 路由，激活 Cron 触发器
4. 设置并回读确认 Cron `*/3 * * * *`
5. 绑定 Worker Custom Domain
6. 完成后启用 Xboard 节点（按记录 `enabled` 决定 `enabled/show`）

新节点部署失败时，会回滚本次新建的自定义域、Worker、KV 和 Xboard 节点并在 `last_error`/`cf_deploy_logs` 记录脱敏错误。已有过成功部署的节点重新部署失败时不删除其远程资源，保留记录供重试。若 Cloudflare 返回 `10405`，通常是 Token 缺少区域级 Workers 路由/自定义域权限；可补权限，或在 Cloudflare 控制台 Workers → 服务 → 域 手动添加主机名后重试。

## 删除

删除记录时同步执行：解绑 Custom Domain → 删除 Worker 脚本（及其 schedules）→ 删除 KV Namespace → 删除 Xboard `v2_server` 记录 → 删除本地账号/域名记录。

如果中途某步失败，记录保留并标记 `failed`，`last_error` 写明失败步骤，可再次点击删除重试。删除日志仍保留在 `cf_deploy_logs`。

## 插件配置项

可以在管理页面点击「通信设置」直接修改以下配置；也可以在 Xboard 插件管理配置中修改。`xb_base` 支持填写公网面板地址、反向代理地址或 frp/Cloudflare Tunnel 映射后的 HTTPS 根地址（只填根地址，不要包含 `/{secure_path}` 后台路径）：修改 `xb_base` 或心跳参数后，需要重新部署既有 Worker 才会写入新的 binding；在「通信设置」中勾选「保存后重新部署全部节点」会自动触发。

- `xb_base`：Worker 调用的 Xboard 面板根地址（例如 `https://xb.example.com`；建议 HTTPS；frp 内网穿透填映射后的公网根地址）
- `xb_auth_ttl`：Worker 授权表缓存秒数，默认 `60`（吊销/到期最晚延迟约 60 秒生效）
- `xb_auth_stale_max`：Xboard 不可用时旧授权表最长容忍秒数，默认 `180`
- `xb_status_interval`：Worker 在线状态心跳秒数，默认 `120`（保留本项目现有在线统计逻辑）
- `xb_traffic_flush_interval`：北京时间固定统计窗口（默认 600 秒，每小时 00/10/20/30/40/50 分切换；范围 60–86400 秒）。从北京时间零点起分窗，最后一窗最多到次日零点。更改设置需重新部署。
- `worker_cron`：Worker 的 Cron 心跳表达式，默认 `*/3 * * * *`（每 3 分钟一次）
- `worker_compat_date`：Worker `compatibility_date`，默认 `2025-11-04`

### v6-auth 连接授权

面板仅对已关联插件的 V2 节点，在客户端请求 `application/json`、声明接受 gzip 且用户表至少 1 KiB 时压缩整份 JSON；返回 `Vary: Accept-Encoding`、`private, no-store` 及弱 ETag。解压后用户字段不变，已有 ETag 仍可命中 304。非插件节点、V1、禁用 gzip 或未声明支持的请求仍走原逻辑。验证：`php tests/Regression/cf-auth-response.php`。

- Worker 在同一个节点、面板地址和密钥配置内只复用已校验的授权快照。不同请求不共享未完成的网络任务。首次加载由本次请求发起，并用 `waitUntil` 保护；请求中断后，其他连接可以在数字租约到期后接管。单次握手等待授权最多 10 秒，后台请求含正文读取最多 25 秒（较慢的成功响应仍可用于后续连接），不跟随重定向。
- 有连接时在 TTL 到期前最多 10 秒后台刷新，使用 ETag 条件请求。只有有效 200（包括空列表）或匹配快照的 304 才能更新有效期。临时断网、502、截断及解析错误不会延长容忍期；`xb_auth_stale_max` 从最后一次成功验证开始计，不是额外叠加在 TTL 上。401/403/404/422 会清除快照。
- 冷启动或已超出容忍期且没有获取新表时，WS 升级返回 503；首帧再检查当前授权。101 仅表示升级完成，不代表用户鉴权与转发成功。原有心跳、流量窗口、绑定和 Cron 不变。隔离验证：`node --test tests/Regression/cf-worker-auth.mjs`。

### v7-status-coalesced 插件在线状态上报

仅适用于插件管理的 Cloudflare `cf-xb-*` Worker；不改普通 V2bX 节点及其 `alive` / `push` 处理。每个 Worker isolate 对面板在线状态请求实行单飞：并发期间只保留最新的完整快照，请求完成后再发送，最短间隔 5 秒；失败时保留最新快照并指数退避（最高 15 秒）。在线状态仍按 `xb_status_interval` 默认 120 秒发送，流量仍由独立的北京时间 600 秒窗口结算，授权、Durable Object、在线用户 300 秒去重及 Cron 心跳不变。

仅绑定的 CF 节点 V2 授权用户表另使用 Redis 30 秒 JSON 缓存及分布式互斥，避免大量 Worker isolate 同时扫描/序列化完整用户表；普通节点、V1 用户接口及其他协议不走此缓存。缓存短于 Worker 的默认 60 秒授权刷新周期；封禁、到期等变更仍按 Worker 既有授权刷新节奏生效。CF 在线设备快照更新也仅对已绑定插件节点走合并与 SQL 节流路径，普通节点逻辑不变。验证：`node --test tests/Regression/cf-worker-auth.mjs`、`php tests/Regression/cf-auth-response.php`、`php tests/Regression/cf-node-presence.php <isolated-local-redis-port>`。

### v5-window 用户流量汇总

仅管理插件部署的 `cf-xb-*` 节点。先部署 Xboard 的 `POST /api/v2/server/cf-traffic`，再按节点更新 Worker。旧版 `/push`、V2bX、用户鉴权、在线状态与 Cron 心跳均保持独立。新版本不把窗口内的累计人数当作当前在线人数。面板需要原有 `v2_meter_batch` 唯一键 `(source,batch_id)` 和事务表，不需要新增表。首次上传创建 SQLite 型 `TrafficWindow`，重新部署复用原绑定。不要把同一命名空间改绑给其他节点。

1. 长连接最多每 300 秒在 Cloudflare 内部保存增量；到达窗口边界先封存旧窗口。短连接在关闭或错误时仅保存剩余字节。内存计数尚未保存时发生异常退出，仍有丢失风险。
2. 每节点一个 Durable Object，按窗口、用户 ID 分别累计上传和下载。最后一个连接关闭不取消 Alarm。默认北京时间整 10 分钟结束窗口，预留约 5 秒接收边界增量，再提交非空批次。超过 500 个用户分批；有迟到数据时追加独立批次。时间窗口严格对齐，实际送达受调度及网络影响。
3. 每次内部存入均有独立事件 ID。短暂失败重试，持续不可用时尝试写独立 KV 应急记录 `xb-meter-v1/`，用原 Cron 恢复；不向旧版接口双投。已确认窗口保留两天事件去重记录，超过该期限的旧应急记录需人工核对，不得盲目重放。监控账号的 Durable Objects 请求、行写入与 KV 配额。
4. 汇总接口沿用 `server.v2` 鉴权，JSON 正文包含 `node_id`、`token`、`batch` 和 `traffic`（用户 ID 映射到上下行字节对）。不要记录原始请求。`batch` 使用 `cfw1-窗口起点Unix秒-窗口秒数-32位随机十六进制`。超时、掉线、错误响应使用同一批次和相同内容重试，只有响应 `status=success` 且 `data.batch` 一致才清理。相同批号不同内容返回 409。
5. 服务器按窗口起点计算北京时间归属日和分时倍率。用户用量、用户日统计、节点日统计和批次回执在一个事务内写入，不为每条短连接创建三个队列任务。已删除或不再属于该节点权限组的用户不再扣费，节点保留原始字节。已在该窗口结束后重置过套餐的账号，只写历史统计。额度扣减及超限处理会延迟至窗口结算后，窗口内的重置无法按秒拆分。

**验证与回退：** `node --test tests/Regression/cf-traffic-window.mjs`（Node 24）、`php tests/Regression/cf-traffic-window.php`、`php tests/Regression/cf-node-manager.php` 均使用隔离环境。线上查看 `v2_meter_batch.source = cf-window:<节点ID>` 的批次时间与数量，检查原接口流量、心跳和 KV 应急记录。回退时先停止新流量计入 v5，保留接收接口、对象导出及绑定处理已封存的批次。不要为回退删除 Worker、命名空间、KV 或去重回执。重启或重装前确认没有待补报数据。


## 日志与排查

- 每条记录列表显示部署状态、Xboard 节点在线状态、在线人数、最近错误
- 部署日志写入 `cf_deploy_logs`，可通过 `GET /api/v2/{secure_path}/plugin/cf_node_manager/logs?domain_id=<id>` 查询（管理员鉴权）
- 日志消息会过滤 Token/密码/Bearer 等敏感内容

## 卸载

先在管理页删除所有节点记录（清理远程 Cloudflare 资源与 Xboard 节点），再禁用并卸载插件。存在关联账号或节点时会阻止卸载，避免丢失远程资源的管理记录。

## 安全

- Cloudflare Token、Worker 管理密码均使用应用 `APP_KEY` 加密存储；不要泄露数据库或 `.env` 中的 `APP_KEY`
- Worker 的 `XB_TOKEN` 来自 Xboard `server_token`，所有节点共用同一个 Xboard 回调鉴权 token
- 备份文件包含上述密钥，请妥善保管
