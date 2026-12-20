# VasmaX2 本地源码审计

## 独立静态复审 · 二次精准精简收口

本轮继续使用隔离工作区 `audit/vasmax2-ec9`，保留上一轮全部未提交修改。四路只读复核分别覆盖 Laravel/数据库、Go/FlowCore、React/Blade 和安装运维/供应链。复核结论没有确认新的 P0 或 P1 业务缺陷。

| 级别 | 证据与处理 | 结果 |
| --- | --- | --- |
| P2 | `deploy/vps.sh:452-461` 的 `manifest_inputs` 漏列无条件加载的 `deploy/docker-ops.sh`、GitHub 凭据 helper、Go 引导摘要、租约协议和 Nginx 配套文件。缺项可能延迟到安装执行阶段才失败，未列入口还可能绕过版本目录的常规文件检查。 | 已补齐清单。`check_source_inputs` 现在在准备阶段拒绝缺失或符号链接的部署入口 |
| P2 | `panel/README.md` 的上游历史区块仍使用 Laravel 11、PHP 8.2 和 Vue3 的当前式措辞，容易与当前 Laravel 12、PHP 8.4、Blade + Alpine 架构混淆。 | 已将中英文历史段落明确标为不适用于当前运行环境，并保留来源资料 |

### 交叉复核结论

- FlowJournal、FlowReceiptBlocks、SignedNodeRequest、FlowPolicy 和 PeriodUsage 的批量授权、序号、哈希、节点/账号/设备归属、ACK 水位、UTC 周期和 UNKNOWN 处理未发现可由源码确认的 P1/P2 缺陷。压缩和恢复仍在签名请求事务内完成。
- Go 节点的签名租约、配置回执、WAL intent、连接快照和精确断连保持节点、核心、journal、版本和时间窗口校验。无限额身份的 gate 映射属于可读性观察，现有策略版本和健康检查不足以证明存在绕过，本轮不改。
- AccountDialog、useScopedRead、Blade 订阅链接和二维码流程的请求竞态、敏感字段清理、状态隔离及错误反馈未发现可确认缺陷。`main.tsx` 仍较集中，但没有证据表明拆分会带来实际收益，本轮不做行数驱动重构。
- 静态工作流中的 `git ls-files -- 'panel/*.php'` 已用 Git pathspec 实际核对，会匹配当前存在的 338 个非 Blade PHP 文件，另有 28 个 Blade 文件被排除，未发现所称的漏检回归。

### 本轮静态边界

PASS：Shell 语法、Go 格式、Linux amd64/arm64 离线 `go vet`、JSON、YAML、Git 差异空白、部署清单存在性和删除入口引用扫描。BLOCKED：PHP CLI、Composer、完整前端依赖。NOT_RUN：测试、构建、容器、服务、数据库、迁移、VPS、浏览器、CI 工作流和真实恢复演练。

## 架构精简 · ec9cdf7 隔离工作区

基于第三轮未提交现场。下文第三轮及更早内容保留原统计和当时的行号。本轮按现有入口查到执行点，计数与验证边界见[覆盖记录](docs/AUDIT_COVERAGE.md)。

| 路径 | 本轮处理与保留的边界 |
| --- | --- |
| 账号、认证 | [统一账号表单](panel/frontend/admin/AccountDialog.tsx)用于添加、编辑和重置。只在需要时加载策略，密码状态留在表单内。管理路由、专门重置权限、首登改密、会话代次仍由后端检查。Blade 和 API 共用[验证码](panel/app/Services/CaptchaService.php)及[密保卡](panel/app/Services/Auth/SecurityCardGuard.php)，保留限流及一次性消费。没有恢复注册或收费入口。 |
| 授权与订阅 | P2。旧 [getSubscribe](panel/app/Http/Controllers/V1/User/UserController.php) 原先直接拼接链接，改用[目录状态](panel/app/Services/SubscriptionCatalog.php)，不符合账号或配额条件时保留字段并返回空值。下载仍复核节点，未把返回链接视为节点可用。页面预览不生成各格式链接，指定格式的复制、二维码只检查该格式。设备列表排除加密凭据列，凭据版本、签名回执、节点租约及归属仍在签发时核对。 |
| 流量与调度 | P2。修改有效期与修改策略共用[重排规则](panel/app/Services/TrafficResetService.php)。仍启用重置时保留已到期计划，定时任务只扫描一次候选 ID，行锁内复查、更新代次和写日志。仅更新用量且额度仍可用的正常账号跳过旧 WebSocket 凭据推送。封禁、轮换、耗尽与恢复仍触发同步。 |
| 连接与节点 | [FlowJournal](panel/app/Services/VasmaX/FlowJournal.php) 批量读取授权证据，逐条核对节点、账号、设备及事件时间。先校验再写入。保留签名事务、WAL 顺序、重放哈希、UTC 归属及撤销后的历史记录。[连接上报](internal/nodeheartbeat/connections.go)只复制展示窗口内的对象，保留全量计数。移除 15 种协议实现中的两组无调用方法，合并 sing-box 入站公共部分，保留协议各自的身份字段及 TLS 行为。 |
| 安装与依赖 | [VPS 入口](deploy/vps.sh)共用 CPU 和内存档位判断，可用内存另行现读。回滚不重选档。移除未注册的网页更新控制器、无读者的版本缓存和对应令牌配置。保留镜像版本、签名校验、一键安装、续装、升级、配对备份、恢复暂存和兼容回滚。[Go 工作区](go.work)登记两个本地模块，构建仍按独立模块解析。 |

自定义部署升级前必须核对[调度进程](deploy/README.md)。Octane 不再重复触发调度。自行开发的插件若直接使用已移除的内部方法，需另外核对。历史密保卡风险及旧资源许可仍见[发布前置条件](docs/RELEASE_CANDIDATE.md)。

## 第三轮 · ec9cdf7 隔离工作区

仅本地静态整改。按根因归为 P0 0 项、P1 3 项、P2 6 项、P3 3 项。下表列出本轮源码处理。历史密保卡核销另列，未把历史风险计为新修复。文件范围见[覆盖记录](docs/AUDIT_COVERAGE.md)。

| 级别 | 证据与处理 | 待验证边界 |
| --- | --- | --- |
| P1 | [节点合表迁移](panel/database/migrations/2025_01_05_131425_create_v2_server_table.php) 24、302、504、576 行附近。回退恢复 Hysteria 版本与混淆标志，拒绝旧表不能还原的混淆密钥及失效父节点。修正 Reality 地址字段和 Trojan 网络设置，在建表前检查即将解码的旧协议 JSON，避免损坏时静默转空。 | 旧迁移不会自动重跑。MySQL DDL 有隐式提交，升级前核对配对备份和迁移差异，隔离验证各代数据。 |
| P1 | [系统配置](panel/app/Http/Controllers/V2/Admin/ConfigController.php) 276 行与 [重置服务](panel/app/Services/TrafficResetService.php) 133 行。在同一事务内按计划和用户加锁，恢复跟随系统的重置日期。启用周期时保留到期项，关闭时取消计划，均不直接清零。 | 原已缺失日期可用现有 fix-null 流程补齐。待验证并发改策略、到期调度和重置审计。 |
| P1 | [一次性凭证](panel/app/Services/Auth/WebCredentials.php) 16 行。验证码、密保卡和邮件链接共享加锁消费，删除无确认时拒绝，密保卡生成和停用使用同一策略锁。 | Redis 故障、并发消费和旧服务下线需实测。 |
| P2 | [找回邮件](panel/app/Http/Controllers/V1/Passport/CommController.php) 31 行及[邮件登录](panel/app/Services/Auth/MailLinkService.php) 24 行。入队失败清理本次凭据并释放发送冷却，保持未知账号统一响应。 | 入队与实际送达分开验收。 |
| P2 | [批量设置](panel/app/Support/Setting.php) 46 行。保留期成组提交，提交后失效缓存。 | Redis 清缓存与数据库提交无法跨系统原子执行。 |
| P2 | [审计轮转](internal/audit/rotate.go) 22 行。从首个空位继续移位，核对当前文件和第一份归档的 inode，已建立硬链接时仅重试切换。 | 单写入者，文件系统需支持同目录硬链接。 |
| P2 | [管理端](panel/frontend/admin/main.tsx) 542、1446、1464 行。验证码请求可取消、超时并隔离迟到结果，只下发所选公钥。目录、节点、保留期读取按页面和版本隔离。 | [用户端](panel/frontend/portal/main.ts) 限制取链接等待时间，浏览器、第三方验证码和二维码下载待验。 |
| P2 | [静态工作流](.github/workflows/static-review.yml) 33 行。[Go 校验口径](docs/UPSTREAMS.md#go-依赖校验)区分外部模块和本地源码。构建脚本显式指定 GOWORK=off。 | 根模块单独 verify 仍 FAIL，双模块临时工作区 PASS。 |
| P2 | [镜像](panel/Dockerfile)、[首装](deploy/panel-ops.sh)、[存储探测](deploy/panel.compose.yaml)。检查 PNG、PDO MySQL、OpenSSL，首装继续要求 Argon2id。使用应用数据库账号检查选库与查询权限。 | 旧存储容器沿用既有设置。 |
| P3 | [连接清单](panel/app/Http/Controllers/V2/VasmaXConnectionController.php) 137 行与仪表盘复用设备计数，定时重置只分批读取候选 ID。 | 新建存储探测间隔从 5 秒改为 10 秒，需实测初始化等待及峰值。 |
| P3 | [趋势图](panel/frontend/admin/TrafficSignal.tsx) 增加日期和双向数值提示，保留表格。单日去重，空区间单列。收紧桌面间距，移动端保留触摸区域。 | 未运行浏览器。 |
| P3 | 移除无工单入口的 MessageResource、7 个已有源码目录的占位文件及三语各 45 条无引用旧业务文案。纠正安装和历史验收资料。 | 历史数据迁移、旧任务拒绝处理、插件拒绝支付接口和历史重置类型保留。 |

### 边界与证据

- 管理员建号由 AdminRoute 和 AdminAccess 限制。未找到网页、V1、V2 的自主建号和邀请码入口。旧邀请表及审计事件保留。账号封禁与停用策略分开，签名回执前不认定远端执行完成。FlowPolicy 第 85 行起核对密钥、日志、版本和到期，FlowJournal 重放核对哈希，PeriodUsage 按 UTC 分别处理日月归属。离线兼容节点仍需确认轮换和停用。
- PASS（静态）。双模块双架构 vet 和 gofmt、TypeScript 5.9.3 noEmit 23 个文件、Tree-sitter 340 个 PHP 加 artisan 与 24 个 TS/TSX、28 个 Blade 指令配对、Shell、YAML、JSON、路由方法和相对文档路径。Composer 内容哈希及直接包、npm 锁与声明、7 个外部 Go 依赖的 zip 和 go.mod 摘要一致。前端只在内存载入 15 个锁定缓存包，Alpine 使用仓库声明。
- 当前 708 项与本地历史 1,726 个 blob 扫描未确认成品私钥或令牌。历史有一个 PEM 头格式字符串，另有此前记录的密保卡截图，已核对截图摘要。未发现预置卡数据。所有者须按[轮换要求](docs/RELEASE_CANDIDATE.md)核销。分支保护和 Rulesets 仅有历史记录，本轮未访问远端。
- BLOCKED。缺 PHP CLI 和 Composer，无法用 php -l 或 Composer 严格验证。未确认生产镜像扩展和锁定上游补丁适用性。NOT_RUN。测试、构建、工作流、服务、迁移、VPS 与恢复演练均未执行。不能据此批准正式发布。

## ec9cdf7 公开仓库静态复核（上一轮）

隔离分支 `audit/vasmax2-ec9`。GitHub main 比给定的 430a584 多一个提交。原 main 的 9 项本地修改已作为工作基础保留。见 [覆盖口径](docs/AUDIT_COVERAGE.md) 与 [逐文件记录](docs/AUDIT_FILES.tsv)。

### 整改与证据

| 等级 | 入口与处理 | 边界 |
| --- | --- | --- |
| P1 | 最近三次静态工作流 49433413109、49311599402、49309738198 都报 setDirectory 未定义。移除旧 setter，[目录读取](panel/frontend/admin/main.tsx) 用 [useScopedRead](panel/frontend/admin/useScopedRead.ts) 按路径、筛选、版本和重试次数隔离请求，切换时取消旧请求。 | 仅本地无输出类型检查，远端未重跑 |
| P1 | 按新的管理员建号策略移除 [网页](panel/routes/web.php)、[V1](panel/app/Http/Routes/V1/PassportRoute.php)、[V2](panel/app/Http/Routes/V2/PassportRoute.php) 自助注册及 [后台](panel/app/Http/Routes/V2/AdminRoute.php) 邀请签发。删除六项专用实现，保留用户、历史表和审计事件。[部署预检](deploy/panel-ops.sh) 拒绝仍含已知注册控制器的候选版本。 | 已运行的旧版及旧运维入口仍须单独处理。升级需重建前端并清理旧路由缓存 |
| P1 | [验证码](panel/app/Http/Controllers/V2/LocalCaptchaController.php) 的 SVG 文本暴露答案，改用 GD 栅格 PNG。[服务](panel/app/Services/CaptchaService.php) 共用场景判定，登录核对 v3 的 login 动作与分数。[配置保存](panel/app/Http/Controllers/V2/Admin/ConfigController.php) 提交前检查 GD 和第三方密钥配对。旧密保卡分步验证没有待发凭证生产者，保留 410 提示。[统一登录](panel/app/Http/Controllers/V1/Passport/AuthController.php) 仍校验密码与密保卡。 | 公钥和密钥非空不证明服务商配置正确。需确认域名、网络和实际登录 |
| P1 | [账号](panel/app/Services/UserService.php) 封禁统一撤销代理和设备凭据。[策略批量更新](panel/app/Http/Controllers/V2/Admin/PlanController.php) 逐账户触发观察者及事务后通知，保留旧组撤权。[托管菜单](internal/menu/main.go) 不再用独立账号重建入站。 | 离线兼容节点无法证明即时断连。需确认新策略回执、租约和旧凭据轮换 |
| P1 | [历史节点迁移](panel/database/migrations/2025_01_05_131425_create_v2_server_table.php) 在 DDL 前拦截无法映射的旧 IP 规则与显式 ALPN，回退预检协议与编号。[模板迁移](panel/database/migrations/2025_07_27_000001_create_v2_subscribe_templates_table.php) 限定清理键，不自动反向删除有数据的模板。 | 不重跑已执行迁移，不恢复已丢失数据。升级前审阅迁移差异并核对配对备份 |
| P2 | [一键安装](deploy/vps.sh) 和 [节点准备](deploy/node-ops.sh) 校验引导归档并复用已核验工件。新装 Low 和 Standard 将 CPU、内存上限写入 Compose 读取的 panel.env。见 [资源预算](docs/LOW_RESOURCE_VPS.md)。 | 旧配置和 Custom 不强制重建存储。1 GiB 不建议同机部署，未测峰值 |
| P2 | [签名密钥](panel/app/Http/Controllers/V2/Admin/Server/VasmaXCredentialController.php) 增加全权管理员只读核对，签发回包丢失后避免重复轮换。设备提交保留同一意图的幂等键。[流量重置](panel/app/Services/TrafficResetService.php) 统一系统默认值，不限期账号按周期首日回退，取消重置后清理过期排期。 | 会话、重发、周期切换与并发仍需验收 |
| P2 | [证书](internal/security/selfcert.go) 加锁并先写私钥，缺证时复用密钥，拒绝覆盖不匹配的既有证书。[日志](internal/audit/rotate.go) 轮转保留原写入句柄直至切换。IPv6 分享地址补齐方括号，无法表达 TLS SOCKS 的导出格式不再降为明文。 | 需实测文件系统失败、并发写入及客户端兼容性 |
| P2 / P3 | [静态 CI](.github/workflows/static-review.yml) 更新固定的 checkout 和 setup-go 提交。三个候选工作流在公开仓库需显式确认曝光范围，上传保留期 7 天。[仪表盘](panel/frontend/admin/DashboardPages.tsx) 合并重复表格，缩小图表，补空状态。 | 无远端变更，未执行工作流或浏览器渲染 |

### 公开历史与部署前条件

- P1 待核销。公开历史中旧密保卡截图仍可达，已核对文件摘要。不能确认线上是否仍使用该卡。请按 [候选发布记录](docs/RELEASE_CANDIDATE.md) 作废可能复用的卡并检查相关登录记录。未展示卡片内容。
- 本地可达 31 个提交、1,726 个不同 blob，其中 39 个二进制。常见私钥块、令牌、带凭据 URL、应用密钥及高风险路径扫描未命中成品凭据。二进制、已删除远端引用、分叉及外部副本不在文本排查保证范围。
- GitHub 查询时 main 未保护、Rulesets 为 0，制品列表为 0。建议验证远端静态任务后要求两个检查并禁止强推和删除。未调整权限、可见性或规则。

### 本地验证

- PASS。两套 Go 模块在 Linux amd64、arm64 的离线 vet，gofmt，16 个 Shell 的 bash -n，Octane 入口 sh -n，12 个 YAML、11 个 JSON，Git 差异空白、文档相对文件路径。
- PASS（限定范围）。按 npm 锁的 integrity 校验本机缓存，在内存中加载锁定的 TypeScript 5.9.3 和类型声明，按 tsconfig 对 23 个文件 noEmit，零诊断。未安装 node_modules。Tree-sitter 解析 341 个 PHP 和 24 个 TS/TSX，Blade 做静态指令核对。npm 直接版本及 Composer content-hash 一致。
- FAIL。Go 1.27.1 的 go mod verify 在本地 replace 的 vasmax/flowcore v0.0.0 报 missing ziphash。单独按 go.sum 核对 7 个外部直接依赖缓存的 zip 和 go.mod 的 h1 均一致。本地模块源路径已核对。未更改锁来掩盖失败。
- BLOCKED。缺 PHP CLI 和 Composer，未运行 php -l 或 Composer 严格验证。未复现上游核心快照补丁应用。
- NOT_RUN。测试、构建、容器、迁移、部署及实际登录、节点同步、流量、备份恢复和低配性能验收均未执行。当前结论仅限源码。

## 2026-12-07 续审六项修复

- **D01/D02**：无批次实时入口以面板接收时间为近似口径，同事务提交账号额度和两份统计，消除提交后分派窗口。旧队列任务仍保留处理入口；碰到无法区分的重置日或已写入 FlowCore 切换标记时，保留失败记录供对账。已序列化的历史统计任务缺少时间据，不回填日期。客户端重发去重仍须使用版本化协议。
- **D03/D05**：令牌保存未成功不签发登录链接。旧合并上报能报告指标写入失败；三类旧单独上报保留既有成功响应，不由监控失败触发重发。
- **D04/D06**：GeoData 在维护锁内清理自有的异常中断暂存目录。独立订阅仅在公网 IP 自动探测失败、已完整发布且账号及输入指纹一致时保留上版；撤权或无法证明时不回退。
- 运行验收仍待授权，包括旧入口请求内同步记账的时延、历史队列跨重置处理、取消订阅及低配容量。没有执行迁移或修改存量数据。

## 2026-12-07 全项目静态续审

基线：`3033486c735c39a0d490786052bedac0289c955a`。本轮在本地工作区修改，不提交、不推送。

| 等级 | 发现及本轮处理 |
| --- | --- |
| P1 | 兼容流量批次按序号入账，最后一个序号可能不是最晚采样。切换仍需停止旧写入、排空、核对原始批次并确认；对于历史兼容收据，另外要求切换时间晚于最大接收时间加 300 秒的保守边界。新入账记录在事务内按同一时钟上限验证，不把接收时间当实际计量。 [切换边界](panel/app/Services/VasmaX/TrafficCutover.php) |
| P2 | 旧合并上报接口可能已经提交流量，再因附带监控或在线状态写入失败返回错误，使旧客户端重发。流量处理失败仍照常传播；只有流量处理已返回时，附带写入错误才返回兼容的成功应答并标记 `telemetry_degraded`。旧无批次接口在流量入队过程中的部分成功以及响应中断仍没有幂等保证。 [合并上报](panel/app/Http/Controllers/V2/Server/ServerController.php) |
| P2 | 升级补齐和强制重算会整批加载账号，强制重算还可能基于过时的行状态写回。合并为按 ID 分批读取，逐项行锁重查；正常到期重置仍沿用原业务路径。 [流量计划](panel/app/Console/Commands/ResetTraffic.php) |
| P2 | 无域名订阅原先对每个账号重复探测公网地址，且响应体无大小上限。复用有界探测，一次发布最多做一轮懒查询，继续优先使用配置项。 [订阅发布](internal/subscription/manager.go) |
| P3 | README 安装示例固定在维护改动之前，且将自动静态检查误写为默认手动。固定示例改到已知基线，区分静态检查和候选制品构建，不承诺生产验收。 [安装入口](README.md) |

覆盖全部 699 个 Git 跟踪文件的内容或结构核查，并针对关键业务链深入阅读。不等于逐行人工审计或运行验证。备份导入和 WAL 对账、Redis 达上限时的旧队列行为、外网订阅和客户端转发、核心重启及低配容量仍待隔离验收。

## 候选发布专项

| 编号 | 等级 | 结果 |
| --- | --- | --- |
| F-66 | P1 | 确认密保卡截图仍在旧 Git 历史。当前工作区图片及引用已移除，线上是否仍用该卡未知。匹配的现有卡必须重发。 [提交、摘要与作废步骤](docs/RELEASE_CANDIDATE.md#敏感信息许可证与发布门槛) |
| F-74 | P2 | 缺少周期采样或只有未确认写入时，日/月额度展示可能暗示用量为零。周期额度改用可空的计量值并保留耗尽布尔值。节点入账及预算预留继续沿用原有执行规则。 [周期账本](panel/app/Services/VasmaX/TrafficLedger.php) |
| F-75 | P2 | 托管备份遗漏 Nginx 与证书。封存面板站点、证书、续期文件及摘要，恢复前验证归档目录。最近备份摘要只列含面板数据清单的封存件。 [网站归档](deploy/panel-web.sh) · [备份、恢复和回滚](deploy/VPS.md#备份恢复和回滚) |

复核了 GitHub 私有仓库只读认证、首次设置的后端权限与签名回执、运维摘要的容器边界和 Low 档配置。宿主机写操作在服务器终端完成。 [候选发布审查](docs/RELEASE_CANDIDATE.md)

## 2026-12-05 工程收尾复核

| 编号 | 等级 | 根因、修复与证据 |
| --- | --- | --- |
| F-65 | P1 | Xray Blackhole 的 UDP 丢弃循环会从带计量的入站管道读取，造成被阻断的上传字节入账。托管入站被该出站阻断时关闭关联并释放队列，非托管路径沿用上游行为。历史统计保留原样。 [Xray 补丁](cores/xray.patch) |
| F-66 | P1 | 历史文档截图展示了完整的管理员密保卡格值，无法确认其使用状态。移除当前工作区图片和双语文档引用。旧 Git 历史仍可能含该图，若格值曾用于仍有效的卡，应作废原卡。 [面板文档](panel/README.md) |
| F-67 | P1 | 核心更新和手工回滚会在未明确识别自有服务的情况下替换二进制，运行状态处理也不一致。更新和回滚先验证 systemd 归属，沿用原单元及配置并保留停机状态。下载的核心二进制先设可执行权限再原子发布。卸载在单元删除或重载失败时保留二进制。 [核心维护](internal/core/manager.go) |
| F-68 | P2 | 旧菜单打开时可能迁移签名托管入站端口，其他端口迁移失败会静默吞掉核心恢复错误。托管节点跳过旧端口迁移；普通节点仅刷新原本运行并受到影响的核心，恢复失败明确反馈。Reality 安装确认核心仍运行后才报告成功。 [安装菜单](internal/menu/install.go) |
| F-69 | P2 | 内联 ACME 路径将邮箱拼入 shell，DNS 凭证覆盖进程环境，并忽略证书文件权限失败。复用参数化安装入口，DNS 凭证仅提供给签发子进程，证书安装复用权限检查。 [证书入口](internal/menu/install.go) |
| F-70 | P2 | 设备只有连接记录或未确认意向时可能显示零，节点详情也漏掉未确认字节。按实际样本展示端点子集、适配器合计与未确认上界，设备和域名零样本显示未知。总览的托管预设周期用 UTC，旧汇总按面板时区。 [流量聚合](panel/app/Services/VasmaX/FlowStatistics.php) · [面板](panel/frontend/admin/main.tsx) |
| F-71 | P2 | 流量分析页沿用隐藏日期，访问记录页面把 24 小时误写为七天并忽略分页。两处趋势共用可见筛选，审计分页和 CSV 采用当前服务器时间窗口，切换过滤或出错时旧列表退出当前视图。保留期边缘只查询有效交集。 [React 入口](panel/frontend/admin/main.tsx) · [审计 API](panel/app/Http/Controllers/V2/Admin/Server/VasmaXAuditController.php) |
| F-72 | P2 | 首次节点激活失败后用户配置被保留，重复使用相同 `--node-config` 会被拒绝。允许重复使用相同的私有配置，目标内容不同时拒绝覆盖。 [节点部署](deploy/node-ops.sh) |
| F-73 | P3 | 清理无调用方的两个 Go 私有函数及探测函数变量，并修正文档示例中的密钥和日志用法。主要节点的出站、客户端规则模板与授权来源边界有独立记录。 [安装菜单](internal/menu/install.go) · [插件文档](panel/docs/en/development/plugin-development-guide.md) |

F-06 仍有 Xray 编码和共享帧回程的计量限制，保留管道口径。F-05 历史聚合继续标为 `legacy_unverified`。 [计量矩阵与归属](docs/FULL_PROJECT_REVIEW.md#最终-xray-路径矩阵) · [逐文件台账](docs/AUDIT_FILES.tsv)


## 2026-12-05 续审

| 编号 | 级别 | 源码处理与证据 |
| --- | --- | --- |
| F-06 | P1 | 扩大已修范围。原生 TCP 上的 Trojan 和无 Vision、无 VLESS 附加加密的 VLESS，下行用客户端方向的实际写入结果计量。VLESS 响应头单独划出，短写仅结算实际接受的载荷。复用与其他封装路径仍保留管道口径。 [核心补丁](cores/xray.patch) · [适用范围](docs/FULL_PROJECT_REVIEW.md#xray-端点计量) |
| F-55 | P1 | 兼容版 Xray 与 sing-box 下载未核验归档摘要就进入解包。根据官方仓库的 Release 元数据匹配精确标签和文件，校验 SHA256 后才进入解包和替换。元数据和归档错误都停止。 [下载元数据](internal/core/release_download.go) · [写入校验](pkg/downloader/downloader.go) |
| F-56 | P1 | 组合安装有可能先加载 Nginx，再因核心启动失败恢复磁盘配置。现在先确认所需核心状态，再生成并提交 Nginx 反代配置。 [组合安装](internal/menu/install.go) |
| F-57 | P2 | 端口迁移覆盖 JSON 顶层其他字段，回滚会改用固定权限。保留剩余字段、原始入站备份与权限，跳过符号链接。 [端口迁移](internal/menu/install.go) |
| F-58 | P2 | 更新时原先停机的核心可能自动启动，更新重启失败时旧二进制恢复后也可能继续运行新进程。仅重新启动原处于运行状态的核心，恢复旧二进制后再次启动并报告实际结果。 [核心管理](internal/core/manager.go) |
| F-59 | P2 | Stash 的普通 TLS VLESS 导出缺少 Vision flow。共用字段序列化，继续沿用客户端版本过滤。 [Stash](panel/app/Protocols/Stash.php) |
| F-60 | P2 | 审计 CSV 下载绕过管理端会话过期处理。共用认证请求及过期反馈，成功响应继续按 CSV 下载。 [管理端](panel/frontend/admin/main.tsx) |
| F-61 | P2 | 默认插件安装成功后，首次启用失败会留下禁用记录并让重跑跳过。新安装在同一记录事务内完成启用，已有明确禁用状态继续保留。 [插件管理](panel/app/Services/Plugin/PluginManager.php) |
| F-62 | P2 | 传统面板初始化只接受邮箱。交互安装使用用户名，既有 `ADMIN_ACCOUNT` 邮箱配置兼容，首次密码继续以 Argon2id 存储。 [初始化命令](panel/app/Console/Commands/XboardInstall.php) |
| F-63 | P2 | 空订阅模板可中断下载，传统 Clash 可列出自身无法导出的传输。模板缺失或明确清空时复用内置默认，Clash 目录和下载按同一格式能力过滤。 [模板回退](panel/app/Models/SubscribeTemplate.php) · [Clash](panel/app/Protocols/Clash.php) |
| F-64 | P2 | Sing-box TCP 旧传输模板的空路径或标量路径会让整体订阅失败，部分格式也会把未知传输当成直连导出。复用兼容路径选择，Mihomo 与 Sing-box 按实际序列化能力过滤，并清理 Sing-box 不可达的 Mieru 调用。 [Sing-box](panel/app/Protocols/SingBox.php) · [Mihomo](panel/app/Protocols/ClashMeta.php) |

核心归档校验依赖 GitHub 官方 Release 的 HTTPS 元数据，未加入独立签名信任链。历史节点映射继续保留原证据等级。已有非空自定义模板保留内容，历史模板或客户端导入是否有效仍需各环境核对。 [审查覆盖与检查结果](docs/AUDIT_COVERAGE.md)

## 2026-12-04 续审

起点为 candidate 的 `main`、`8f921cf11bed39a9ca142932e2534b4ac549d083`，开工时远端 main 同一 SHA。前轮在表中的证据继续保留。

| 编号 | 级别 | 源码处理与证据 |
| --- | --- | --- |
| F-05 | P1 | 增加查询隔离。历史排行按表中的 `server_type + server_id` 标为 `legacy_unverified`，当前节点详情只查其签名事件与托管统计。子节点、同协议旧 ID 复用及同日累计都不能通过现表反推原节点。全局汇总和账本原行保留。 [历史排名](panel/app/Services/StatisticalService.php) · [归属处置](docs/FULL_PROJECT_REVIEW.md#历史节点归属) |
| F-06 | P1 | 部分修复。Xray 直连 Freedom 的 TCP 和 UDP 上行改用目标 socket 写入返回值。DNS 和路由丢弃发生在预留之前，部分成功按返回长度结算。下行编码和共享帧的载荷映射仍待完成，历史数字保留原口径。 [核心补丁](cores/xray.patch) · [覆盖与剩余边界](docs/FULL_PROJECT_REVIEW.md#xray-端点计量) |
| F-21 | P1 | 独立数据库备份以前假定目录已存在，并从未解析的静态配置读连接。新建私有目录，使用连接实际配置，用参数数组启动转储，密码仅写私有临时客户端配置。CLI 和文件检查覆盖 MySQL、SQLite 分支。移除唯一使用的 spatie/db-dumper。 [备份源码](panel/app/Console/Commands/BackupDatabase.php) |
| F-22 | P1 | 旧节点删除若移除已签名节点，会使现有 WAL 的接收路径失去节点身份。删除检查与签名、轮换使用相同锁顺序，已经签发凭证的节点走维护停用，保留历史。 [旧管理入口](panel/app/Http/Controllers/V2/Admin/Server/ManageController.php) |
| F-23 | P2 | 公网地址探测有读取上限及地址族缺口，证书余量不足一日会误报过期。复用有界 HTTP 探测并区分 IPv4/IPv6，按真实有效时间计算证书状态。 [地址探测](internal/sysinfo/detect.go) · [健康检查](internal/sysinfo/health.go) |
| F-24 | P2 | 访问策略页的列表和选项竞争写同一错误，保存中还能改输入。使用独立读取状态和共享写入锁。用户详情、访问策略选项和列表分别报告读取失败。详情可以单独重试，导航清理密码临时字段。窄屏触控、焦点提示和弹窗遮罩已复核。 [访问策略](panel/frontend/admin/PlansPage.tsx) · [管理端](panel/frontend/admin/main.tsx) |
| F-25 | P2 | 邮件投递的常驻进程可继续使用缓存的旧 SMTP 传输，原 `encryption` 未传给当前 Symfony 的 TLS 参数。面板覆写时创建实际使用对应配置的传输，TLS/STARTTLS 按配置执行。 [邮件服务](panel/app/Services/MailService.php) |
| F-26 | P2 | 一些配置接受数组或任意大整数，直接造成订阅模板写入错误或极端轮询参数。补齐文本、JSON、协议和整数边界；兼容账户订阅 API 复用安全 URL 构造。 [配置规则](panel/app/Http/Requests/Admin/ConfigSave.php) · [兼容订阅入口](panel/app/Http/Controllers/V1/User/UserController.php) |
| F-27 | P1 | 同一 Telegram 聊天可以重复绑定账号，读取第一条会把其他账号的流量或订阅凭据显示给该聊天。绑定时在聊天锁与账号事务内检查，历史多重绑定拒绝读取，订阅生成检查账号和 URL。异常日志缩减至异常类别。 [插件](panel/plugins/Telegram/Plugin.php) |
| F-28 | P2 | 设备同步遥测每行重复转换节点 ID，导致设备数与节点数共同放大开销。每次查询建立一次节点集合，再按 ID 查找。 [设备遥测](panel/app/Services/VasmaX/DeviceTelemetry.php) |
| F-29 | P3 | 旧订阅展示 Blade 无代码入口，包含已由实际用户订阅中心替代的内联复制与二维码模板。删除旧视图，原订阅路由、格式、账户与设备凭证保留。 [活动订阅路由](panel/routes/web.php) |
| F-30 | P1 | 邮箱验证码未绑定签发时的会话代次。按账号和代次校验，改密、管理员重置或停用后旧码失效。邮件队列载荷启用加密，认证邮件不使用正文日志传输。部署切换时已缓存的旧格式验证码需重新申请。 [发送入口](panel/app/Http/Controllers/V1/Passport/CommController.php) · [恢复检查](panel/app/Services/Auth/LoginService.php) · [队列加密](panel/app/Jobs/SendEmailJob.php) |
| F-31 | P2 | VPS 恢复条件调用会抑制 Bash 的自动退出，非法备份 ID 检查可能继续执行。校验失败显式返回，只把通过摘要核验的路径设为恢复来源，将两个已加载的部署脚本列为候选版本必备文件。恢复点仅复制封存清单中的普通文件，拒绝异常路径，复核面板配套清单与暂存件摘要。 [VPS 入口](deploy/vps.sh) |

| F-32 | P2 | 部分客户端导出缺失必填混淆模式会中断整个订阅。相关格式在目录与真实下载共用过滤，Stash 可省略未配置的可选主机。Quantumult X 使用正确的 IPv6 地址括号，Loon 兼容单项配置。Surge 和 Surfboard 单次展开模板，保留节点中的原始文字。 [导出资格](panel/app/Support/AbstractProtocol.php) · [真实订阅](panel/app/Http/Controllers/V1/Client/ClientController.php) |
| F-33 | P2 | 界面轮换确认仅提到通用链接，实际设备链接也由账号令牌派生。用户和管理端已说明影响及换新流程，代理凭证继续独立。 [个人中心](panel/resources/views/portal/subscriptions.blade.php) · [派生](panel/app/Services/SubscriptionCatalog.php) |
| F-34 | P1 | 本地验证码的校验记录未区分类型，安全设置加载失败时也可能使用默认关闭的验证码配置。挑战按类型单次使用并检查保存结果，登录核验要求安全设置可用。旧挑战在部署切换时须刷新。 [本地验证码](panel/app/Http/Controllers/V2/LocalCaptchaController.php) · [设置读取](panel/app/Support/Setting.php) |
| F-35 | P1 | 节点菜单生成的 sing-box 路由规则包含不受支持的字段，Xray 重复写入可能保留旧规则。按锁定核心格式生成规则，保留同文件其他配置，失败原子恢复并报告恢复错误。地区选择器仅适用于 Xray，托管 sing-box 在写入前拒绝旧 geosite/geoip 并保留运行配置。 [规则写入](internal/route/manager.go) · [托管规则](internal/route/panel.go) |
| F-36 | P2 | 旧日报任务会吞掉持久化失败并输出成功。任务按保存结果返回退出状态，定时避免重复执行。提醒邮件用账号 ID 游标遍历，减少并发变更引起的漏选，过期在线清理仅选取主键。 [日报](panel/app/Console/Commands/XboardStatistics.php) · [提醒](panel/app/Services/MailService.php) |
| F-37 | P2 | 两个 Tidalab 兼容入口在缺少缓存请求头时传入 null。缺省头按正常首次请求处理，Trojan 本地管理端口限制为合法整数。 [Shadowsocks](panel/app/Http/Controllers/V1/Server/ShadowsocksTidalabController.php) · [Trojan](panel/app/Http/Controllers/V1/Server/TrojanTidalabController.php) |
| F-38 | P1 | 旧用户访问来源的流量重置缺少行锁内的到期复查。手动重置也在锁内复核账号状态与角色，兼容接口带当前重置代次。定时任务分块读取，数据库异常反映到失败计数和退出码，日志仅包含账号 ID 与异常类型。 [重置服务](panel/app/Services/TrafficResetService.php) · [定时命令](panel/app/Console/Commands/ResetTraffic.php) |
| F-39 | P2 | 证书状态根据截断天数判定，将不足一天的有效证书显示为过期。改用证书有效时间窗口。证书安装失败或私钥权限设置失败时停止更新配置，DNS 签发凭据限定在签发子进程。 [证书读取](internal/config/tls.go) · [签发菜单](internal/menu/tls.go) |
| F-40 | P1 | 节点上报旧断连回执时，面板可能在同一次响应派发下一条命令。如果清理旧回执文件失败，原节点代码会跳过这条仅派发一次的命令。节点在签名成功响应后执行新命令并原子替换回执，文件失败时保留内存待上报结果。 [节点回执](internal/nodeheartbeat/flow.go) · [面板派发](panel/app/Http/Controllers/V2/VasmaXConnectionController.php) |
| F-41 | P1 | 托管节点先通过旧接口加载端口、证书域名、路由等基础设置，再应用签名账号快照。升级后的签名节点一起获取基础设置和账号设备列表，校验节点 ID 和核心配置字段，共同纳入版本与回执。旧节点仍可使用现行协议，独立升级时先更新面板。 [同步入口](internal/sync/desired.go) · [签名快照](panel/app/Services/VasmaX/NodeDesiredState.php) |
| F-42 | P2 | 旧管理员列表和 CSV 使用旧订阅 URL 生成器，跳过生产 HTTPS 限制。改用统一订阅链接校验，CSV 按主键遍历并移除异常原文与邮箱。旧订阅重置倒计时优先使用已保存的时间。管理端搜索保留单字符 `0`。 [兼容用户控制器](panel/app/Http/Controllers/V2/Admin/UserController.php) · [重置倒计时](panel/app/Services/UserService.php) |

### 本轮新增整改

| 编号 | 级别 | 根因、处理及静态证据 |
| --- | --- | --- |
| F-43 | P1 | Xray 的旧管道事件和新的目标上行如果混用同一统计标签，会把本地确认和旧口径混在一起。增加写前意向和结算的可选标记，在同一事务写入原统计和确认子集。保留旧事件哈希，旧节点无法读取或确认新标记范围。 [本机协议](flowcore/control.go) · [签名校验](panel/app/Http/Controllers/V2/Server/FlowJournalController.php) · [统计](panel/app/Services/VasmaX/FlowStatistics.php) |
| F-44 | P1 | 已启用账号换 UUID 后，节点操作曾继续复用旧回执。签名快照保存该次凭证摘要，账号导出和管理状态比较当前摘要；设备继续按自身凭证版本确认。旧回执由下一次应用补齐。 [快照回执](panel/app/Http/Controllers/V2/Server/VasmaXDesiredStateController.php) · [订阅目录](panel/app/Services/SubscriptionCatalog.php) |
| F-45 | P1 | 源码卸载仅凭程序文件由 root 所有就可能删除无归属的文件。逐件核对活动版本工件摘要及服务归属后再操作。独立安装器找不到可核对的服务时保留程序。 [源码卸载](deploy/node-ops.sh) · [独立卸载](install.sh) |
| F-46 | P1 | 节点静态资源部署使用 Nginx 共享站点根目录，更新可能替换宿主机默认站点。新生成配置用 VasmaX 独立目录，解包跳过隐藏路径，成功后只保留原站点回退件。 [静态资源部署](internal/nginx/fakesite.go) · [站点根目录](internal/nginx/manager.go) |
| F-47 | P2 | 损坏或超大的本机断连回执可占用内存或持续阻塞报告。以普通文件有界读取，校验计数及状态。原子替换回执后同步父目录，写入失败保留内存重试。坏回执使对应结果保留未确认，其他命令轮询继续。 [回执恢复](internal/nodeheartbeat/flow.go) |
| F-48 | P2 | 旧节点在线接口可能向队列提交非数组，新版兼容报告可在计量入账后才发现其他字段结构异常。先检验报告结构，再写缓存、队列或账本。管理路由的重复节点排序注册已合并。 [旧在线接口](panel/app/Http/Controllers/V1/Server/UniProxyController.php) · [合并报告](panel/app/Http/Controllers/V2/Server/ServerController.php) |
| F-49 | P2 | 节点分享链接预览可把数组参数映射成协议字段，解析时也处理了从未使用的凭证和标题。只保留目标地址和标量参数，限制参数数，验证 VMess 字段类型和 JSON 深度。 [分享链接预览](panel/app/Http/Controllers/V2/Admin/Server/ParseShareLinkController.php) |
| F-50 | P2 | 跨午夜的节点倍率区间无法命中，旧协议别名大小写和在线截止时刻也存在不一致。保留区间配置原顺序，正确比较跨日时间，统一别名及截止处理。兼容节点编辑拒绝数组地址和负倍率。 [模型](panel/app/Models/Server.php) · [编辑规则](panel/app/Http/Requests/Admin/ServerSave.php) |
| F-51 | P2 | 签名节点菜单使用旧共享令牌检查连接，也可更改已绑定的面板或节点 ID。对签名节点使用签名快照检查，保留独立和托管切换。旧节点 ID 与外部端口使用完整整数解析。远程订阅变更提示重新生成。 [节点菜单](internal/menu/xboard.go) · [端口](internal/menu/port_menu.go) · [订阅](internal/menu/subscription_menu.go) |
| F-52 | P2 | 通用及 Shadowrocket 导出把历史 TCP 传输配置中的空数组或单字符串直接交给随机数组选择，可能使整个订阅失败。共用标量选取逻辑，合法列表仍可选择，缺失主机不再填充示例。 [通用导出](panel/app/Protocols/General.php) · [Shadowrocket](panel/app/Protocols/Shadowrocket.php) |
| F-53 | P1 | 已禁止的主题上传仍保留无生产路由的 Controller 和文件写入方法。移除这些方法及失去唯一调用方的 `SafeZip`，保留原兼容 URL 的 403。主题删除拒绝符号链接，失败时保留配置并报告。 [主题服务](panel/app/Services/ThemeService.php) · [兼容路由](panel/app/Http/Routes/V2/AdminRoute.php) |
| F-54 | P2 | 协议菜单显示了 Reality 私钥。局部改速或修改拥塞算法会重启所有核心，应用失败后也可能误报恢复成功。菜单只显示公钥，调整只调用目标核心，输入或应用失败按实际错误反馈。 [协议菜单](internal/menu/protocol_menus.go) |

本轮新增整改 12 项，P1 五项、P2 七项。前序 22 项继续保留。F-05 的旧记录归属保持 `legacy_unverified`，没有发现可据以回填的映射。F-06 的下行及定制出站尚未达到端点计量。 [当前覆盖及验证](docs/AUDIT_COVERAGE.md)

## 本轮深度复查

起点为 `main` 的 `8f921cf11bed39a9ca142932e2534b4ac549d083`。原有工作区修改保留。

| 编号 | 级别 | 根因与处理 | 静态证据 |
| --- | --- | --- | --- |
| F-01 | P1 | Horizon 档位变量未初始化。Low 固定一个队列 Worker，Standard 合计最多五个，Custom 校验 1–8。 | 安装器写入档位，Horizon 和 Octane 分开读取。[队列配置](panel/config/horizon.php) |
| F-02 | P1 | 节点回滚复制遗失 API Token 加密标记。将复制移到配置包，保留落盘加密标记。 | `LoadConfig → Clone → SaveConfig`。[配置](internal/config/config.go) · [安装菜单](internal/menu/install.go) |
| F-03 | P1 | 菜单回滚可能跨失败继续启动其他核心，并忽略停机错误。先停服务，全部恢复和启用状态成功后才恢复运行。 | 核对新旧快照回滚和失败停止路径。[回滚](internal/rollback/manager.go) |
| F-04 | P1 | 旧账号清理可能硬删有历史引用的用户，导致后续入账缺用户。兼容命令只查询候选数。 | 核对用户外键和 WAL 批次入账。[兼容命令](panel/app/Console/Commands/ClearUser.php) |
| F-05 | P1 | 2025 节点归并重新分配 ID，旧统计仍保存历史 ID。存量数据库可能混有两段记录。 | 缺少迁移前映射、切换时点和源统计，未对存量数据自动重归属。[历史归并](panel/database/migrations/2025_01_05_131425_create_v2_server_table.php) |
| F-06 | P1 | 前序复核发现 Xray 的内部管道可在中断时释放已入队的未转发缓冲。 | 本轮 Xray 直连上行改用实际写入长度。其余路径的管道计量及协议边界见专题。 [Xray 端点计量](docs/FULL_PROJECT_REVIEW.md#xray-端点计量) |
| F-07 | P1 | 历史 Trojan 迁移将网络参数存为嵌套 JSON 字符串，模型把它读作单元素列表。读历史值时解码旧表示。 | 核对 V2 节点接口与 Go 配置类型。[节点模型](panel/app/Models/Server.php) |
| F-08 | P2 | 定时清理删除旧用户和节点聚合，旧统计的总量随记录删除下降。保留已有聚合。 | 继续清理过期管理记录和临时观测。过去已清除的数据需从配套备份核对。[定时任务](panel/app/Console/Commands/ResetLog.php) |
| F-09 | P2 | 托管节点可修改实际只用于旧账本的倍率。节点详情展示计量口径，保存接口校验变更。 | 核对 Flow Journal 与额度的共同字节单位和旧倍率读写。[节点详情](panel/app/Http/Controllers/V2/Admin/Server/VasmaXMaintenanceController.php) |
| F-10 | P2 | 资源采样错误被转换为零，IPv6 UDP 建连被表述为远端可达。仅发送完整采样，明确 IPv6 本地路由口径。 | 状态采样与流量上报独立。[资源采集](internal/sysinfo/resource.go) · [健康检查](internal/sysinfo/health.go) |
| F-11 | P2 | VPS 缺 Go 或版本过旧时依赖手工诊断。准备新工件时复用已有的依赖授权入口，核查引导版本和最终工具链。 | Debian 系使用 `golang-go`，RPM 系使用 `golang`。[节点安装](deploy/node-ops.sh) · [Go 工具链](https://go.dev/doc/toolchain) |
| F-12 | P2 | 托管面板构建与首次安装依赖可变镜像标签。固定五个 OCI 镜像索引。 | 核对索引正文摘要和 Linux 双架构，已有存储容器保持自己的升级流程。[Dockerfile](panel/Dockerfile) · [Compose](deploy/panel.compose.yaml) |
| F-13 | P2 | 建号和重置密码交互重复，输入默认明文且复制错误反馈不稳定。共用临时密码字段、显式显示开关和就地反馈。 | 核对两个保存接口、密码规则和等待状态。[管理端](panel/frontend/admin/main.tsx) |
| F-14 | P2 | 订阅反馈位于触发操作之外。已将复制反馈移至表单，二维码进度移至对话框。 | 核对同源 CSRF、会话过期和剪贴板失败分支。[Alpine](panel/frontend/portal/main.ts) |
| F-15 | P2 | `APP_ENV` 缺省时，应用默认生产而会话 Cookie 缺省未设 Secure。统一生产默认值。 | 核对 Laravel 会话配置及托管环境。[Cookie](panel/config/session.php) |
| F-16 | P2 | UFW 英文状态匹配依赖系统语言。状态读取子进程固定语言。 | 核对防火墙后端选择及规则所有权。[UFW](internal/firewall/ufw.go) |
| F-17 | P2 | 旧管理统计可请求无上限分页或异常排行时间，可能耗尽面板和数据库资源。单页最多 200 条，排行比较窗口最多 90 天，校验时间顺序并保留省略参数时的默认值。 | 核对旧 V2 管理路由、完整管理员授权、请求校验和响应结构。[统计控制器](panel/app/Http/Controllers/V2/Admin/StatController.php) |
| F-18 | P1 | Xray 补丁移除了 `XUDP.GlobalID`，`Session.Close` 仍引用该字段。保留会话字段并在创建时赋值，等待复用和关闭的索引继续包含认证标签。 | 在锁定上游快照应用功能与依赖补丁，核对赋值、关闭引用、Go 格式和更新后的补丁 SHA256。[补丁](cores/xray.patch) |
| F-19 | P3 | 用户名登录失败仍提示检查邮箱。改用通用账号提醒，覆盖管理员端、Blade 和兼容 API。 | 核对用户名与邮箱共用认证服务及三种语言资源。[登录服务](panel/app/Services/Auth/LoginService.php) |
| F-20 | P2 | Clash、Clash.Meta 与 Stash 在序列化之后替换站点名，含 YAML 标点的名称可能破坏订阅，也会误替换节点字段。先展开模板名称，再加节点并序列化。直连域名去掉 HTTP 端口。 | 核对三个导出入口、通用模板、代理组与规则引用。实际客户端导入待确认。[模板替换](panel/app/Support/AbstractProtocol.php) |

20 项问题中，P1 有 8 项，P2 有 11 项，P3 有 1 项。18 项已有代码修复。工程限制是 Xray 的计量边界和历史节点统计归属。当前已审范围内未确认 P0。 [逐文件状态](docs/AUDIT_FILES.tsv) · [覆盖报告](docs/AUDIT_COVERAGE.md)

## 个人 VPN 候选版整改

本轮基线为 `main` 的 `8f921cf11bed39a9ca142932e2534b4ac549d083`。开工时远端 `main` 与本地 HEAD 一致。修复保存在候选工作区，前轮未提交修改保留。

| 编号 | 级别 | 根因和修复 | 范围与静态证据 |
| --- | --- | --- | --- |
| VPN-01 | P1 | 旧管理 API 可将账号分配给已归档策略。同一事务中先锁定未归档策略，再锁定账号，改派时应用未被请求覆盖的默认值。 | 核对创建、两个更新入口、归档以及批量同步的写入顺序。 [旧管理入口](panel/app/Http/Controllers/V2/Admin/UserController.php#L236) · [当前管理入口](panel/app/Http/Controllers/V2/Admin/VasmaXOperationsController.php#L80) |
| VPN-02 | P1 | 强制更新策略漏写日/月配额及连接上限。使用与建号共享的默认限制映射批量更新。 | 核对模板字段、账号字段和节点租约的读取。已有有效期与上下行账号覆写保持原值。 [策略保存](panel/app/Http/Controllers/V2/Admin/PlanController.php#L29) |
| VPN-03 | P1 | 旧用户更新接口允许负的上下行流量。限制人工输入为非负且可在客户端无损表示的字节数。 | 核对验证、兼容账号更新及额度比较。历史值未迁移。 [输入校验](panel/app/Http/Requests/Admin/UserUpdate.php#L18) |
| VPN-04 | P1 | 畸形 Xray Stats 记录可被当作某方向的零值写入累计基线。异常数值和重复计数拒绝整次采样，保留上一组持久水位。兼容省略的 protobuf 零值和凭证标签。 | 核对锁定上游零值序列化、两种响应格式和持久化前的错误路径。原版核心重启后的未采样尾量仍未知。 [统计解析](internal/traffic/xray_stats.go#L59) |
| VPN-05 | P1 | 受控 sing-box 节点配置中明示的证书无法读取时可能落入默认路径或自签路径。显式证书缺失时中止生成并保留当前运行配置。 | 核对证书查找、生成及配置更新边界。实际续期和核心热加载需在目标机验证。 [托管配置](internal/sync/loop.go#L490) |
| VPN-06 | P2 | 管理端编辑发送完整读取记录及未编辑配额，可能阻止改派时使用新模板默认值。只提交允许编辑且实际变更的值，原有仅邮箱账号仍可编辑。 | React 无输出类型检查通过，核对服务端 PATCH 默认值及身份条件。 [用户表单](panel/frontend/admin/main.tsx#L24) |
| VPN-07 | P2 | 旧 v2board 主题应用包仍可由主题发布任务提供，包含结算调用。移除相关应用包、语言模块及绑定样式，兼容模板链接至 Blade 用户中心。 | 核对管理路由、主题发布目录、旧支付回调 HTTP 410 和非商业插件边界。 [兼容模板](panel/theme/v2board/dashboard.blade.php) · [架构记录](docs/NON_COMMERCIAL_ARCHITECTURE.md) |

本轮确认并修改 5 个 P1、2 个 P2。未在本轮重审范围内确认 P0。未完成项为完整文件深审、历史第三方资源和部署镜像核验、跨平台防火墙自动化，以及实际运行、性能和故障恢复验收。 [逐文件覆盖](docs/AUDIT_COVERAGE.md)

首次同机安装新增交互入口、Hysteria2／AnyTLS、签名节点初始化、可选的专属 UFW VPN 规则、自动资源档位。初始化读取原有 PHP 模型和节点协议，秘密经标准输入和 root 私有事务文件交换。已有服务配置、网站端口和其他防火墙规则由部署者维护。 [安装与维护](deploy/VPS.md) · [节点初始化](panel/app/Console/Commands/ProvisionLocalNode.php)


## Blade 迁移静态复核

本次复核覆盖 Blade 表单、加密会话、CSRF、验证码、账户与设备流量、订阅授权、二维码、资源发布和依赖锁。受保护数据的来源仍为真实 Laravel 服务与节点记录。旧 Vue 入口与专用依赖已从线上构建清理。历史审查中的 Vue 路径与验证记录对应迁移前的实现。 [前端架构与验证边界](docs/FRONTEND_ARCHITECTURE.md)


本轮基线为 `158251de938bef18101e9c199363a85d002002b8`。审查范围包括 Go 节点与旧兼容入口、两套代理核心的固定补丁、FlowCore、Laravel 路由与数据表、React 管理端、Vue 个人中心、依赖锁、安装脚本、CI 和部署样例。以下结果来自静态源码及配置。协议运行、部署和安全验证见下方待验收项。

## 整改结果

### 第二轮静态复查

本轮确认并修改 12 项问题，其中 P1 4 项、P2 7 项、P3 1 项。P0 没有新的已确认发现。以下记录描述源码整改和静态证据，完整文件覆盖与运行边界单独记录。 [逐文件状态和静态结果](docs/AUDIT_COVERAGE.md)

| 编号 | 根因与修改 | 静态复核和影响范围 |
| --- | --- | --- |
| R2-P1-01 | 兼容节点原地清零和整批重传缺少可重放身份。改为累计快照，先持久化批次 ID 和序号并同步文件与目录，再发送。面板将两项唯一约束、账号流量、统计与收据放入同一事务。 | 核对批次原文摘要、序号冲突、重复 ACK、刷盘失败、跨模式切换和备份水位。升级前的无标识缓存和旧队列仍需对账。 [Go 台账](internal/traffic/reporter.go) · [面板台账](panel/app/Services/VasmaX/LegacyTrafficLedger.php) · [备份](deploy/VPS.md#备份恢复和回滚) |
| R2-P1-02 | 生产 HTML 错误页直接显示异常消息，可能泄露内部路径和异常上下文。统一显示服务错误提示。 | 核对 Laravel 的 HTML 异常渲染和模板变量。 [错误页](panel/resources/views/errors/500.blade.php) |
| R2-P1-03 | 独立 Nginx 订阅目录继承 root 私有配置权限，且存量配置存在未经确认覆盖风险。使用单独可授权的目录、0640 文件和符号链接限制，隔离远程订阅源，生成带版本的双栈模板，并在替换现有站点前确认。 | 核对订阅生成、过期目录清理、文件快照恢复和容器挂载边界。工作进程实际权限与强制访问控制留待目标机验证。 [模板](internal/nginx/template.go) · [生成器](internal/subscription/manager.go) · [运维说明](deploy/VPS.md#更新及日常操作) |
| R2-P1-04 | 核心策略更新时，旧有效门控快照可能短暂保留。刷新前先失效，并在取得策略后复查核心健康版本和策略代号。 | 核对 Gate 和节点心跳的快照发布顺序，运行时并发尚未验收。 [Gate](internal/flowcontrol/gate.go) · [节点心跳](internal/nodeheartbeat/flow.go) |
| R2-P2-01 | 公告请求验证弱于数据库约束，可尝试写入未建列的 `popup`，排序失败统一返回 500。统一编辑和创建的字段约束，按正文实际字节校验，排序按主键顺序锁定并返回冲突。 | 核对 React 表单、Laravel 两个写入口、公告表和 Vue 的发布过滤。 [公告控制器](panel/app/Http/Controllers/V2/Admin/NoticeController.php) · [输入约束](panel/app/Http/Requests/Admin/NoticeSave.php) |
| R2-P2-02 | API 直接把任意语言头传给应用，并在请求后留下已修改的语言状态。校验语言标识并在请求结束后恢复。 | 核对 API 中间件顺序和语言资源名。 [语言中间件](panel/app/Http/Middleware/Language.php) |
| R2-P2-03 | 邀请码的用户字段绕过了历史可见性开关。默认响应撤去无条件的用户字段。 | 核对资源转换与原条件分支。 [当前私用版](docs/NON_COMMERCIAL_ARCHITECTURE.md) |
| R2-P2-04 | 管理面板调试组件可能因部署配置错误在生产环境开启。生产环境固定关闭。 | 核对环境判定与原有非生产配置。 [调试配置](panel/config/debugbar.php) |
| R2-P2-05 | 用户节点目录的缓存键只基于节点缓存标识，请求用子串判断验证标记。用实际响应生成 ETag，按 HTTP 语义核对，并将缓存范围限制为当前用户。 | 核对用户授权、资源字段、200／304 和缓存响应头。 [用户节点目录](panel/app/Http/Controllers/V1/User/ServerController.php) |
| R2-P2-06 | Nginx 重定向直接拼接配置，旧标记删除假定文件尾部有换行。约束路径和目标 URL、复用标记定位，配置重载失败时恢复原内容并报告失败。 | 核对同路径替换和删除、模式保留和 URL 日志脱敏。 [重定向管理](internal/nginx/redirect.go) |
| R2-P2-07 | 路由筛除空值后保留稀疏数组，返回 JSON 对象时 Go 拒绝解析列表。管理员提交无效路由或分组 ID 也可能报内部错误。写入时验证字段，读取旧路由时重新编排数组索引。 | 对照数据库文本长度、管理接口的请求参数和 Go `[]string` 接口。 [路由写入](panel/app/Http/Controllers/V2/Admin/Server/RouteController.php) · [节点路由下发](panel/app/Services/ServerService.php) |
| R2-P3-01 | 旧清零计数器、通用过滤 Trait、被当前验证器取代的注册和账务表单类，以及 Telegram 未接入的空解绑方法已经失去调用点。 | 搜索生产路由、动态映射、调用及模型引用，保留禁用注册的兼容入口、旧 Telegram 实际功能和历史迁移。 历史注册服务已移除，见 [现有认证路由](panel/app/Http/Routes/V1/PassportRoute.php) |

已记录的数据风险包括旧设置表迁移的 `uniqid()` 未建立唯一索引，以及历史回退步骤可能缩短设置和图标字段。现有重复设置值无法由静态源码确定，历史迁移和用户数据原样保留。 [设置表迁移](panel/database/migrations/2023_08_14_221234_create_v2_settings_table.php) · [已知边界](docs/FULL_PROJECT_REVIEW.md#本次未闭环项)

### 私用产品范围

按最新要求撤回第二轮支付网关查单和关单改动，关闭 Web 商业入口、旧网关回调和结算调度。权限方案保留账号所需的节点、协议、速率、流量和设备配置。原始数据和上游来源继续保留。 [私用版与历史数据](panel/docs/vasmax/billing.md)

### 全仓静态复查

逐文件登记和审查进度见 [覆盖报告](docs/AUDIT_COVERAGE.md)。下表记录本次确认并修复的源码问题。物理文件盘点、语法检查和逐文件人工审查分别计数。

| 优先级 | 根因、修复和影响 | 静态复核 |
| --- | --- | --- |
| P0 | 旧版本生成空名单的 SOCKS 入站时，sing-box 会允许匿名认证。生成器在无用户时输出空入站数组，同样处理拒绝空名单的 Naive。 | 核对锁定版本的认证初始化，以及安装、菜单和同步对空数组的消费。[入站生成](internal/protocol/inbound_expand.go) |
| P1 | Xray 单元校验使用 `slices.Contains` 时缺少导入。补齐标准库导入。 | 核对导入与调用，两个 Linux 架构的 Go 包载入通过。[核心管理](internal/core/manager.go) |
| P1 | 五种 Nginx 后端入站关闭 Xray TLS 且默认监听全部地址。显式绑定 IPv4 回环，与 Nginx upstream 对应。 | 核对 VLESS WS／gRPC、Trojan gRPC、VMess WS／HTTPUpgrade 生成器和 Nginx。 [VLESS](internal/protocol/xray_vless.go) · [Trojan](internal/protocol/xray_trojan.go) · [VMess](internal/protocol/xray_vmess.go) |
| P1 | 本地用户读取错误被当成空表，恢复任务可能覆盖原始记录，或恢复已删除的账号。加载错误停止处理，仅在独立模式且用户文件缺失时从旧配置迁移。一次保存迁移结果。 | 核对菜单、守护进程、空文件与缺失文件分支。[用户表](internal/user/manager.go) · [入口](cmd/vasmax/main.go) |
| P1 | 订阅密钥读写失败时使用临时值，生成后还可能清理仍在用的旧目录。并发创建使用文件锁，失败向上返回，生成和清理保留原目录。 | 核对链接展示与生成使用同一密钥来源。[密钥](internal/subscription/salt.go) · [生成](internal/subscription/manager.go) |
| P1 | 尚可收款的网关订单在旧版本可能被主动或自动取消。上轮增加了绑定渠道状态和取消检查，私用版已退出该流程。 | 核对历史订单源码与当前队列边界。[私用版](panel/docs/vasmax/billing.md) |
| P1 | 旧节点流量接受负数及越组账户。四种兼容入口共用整数、长度、用户组与协议权限校验，再派发统计和计费作业。 | 核对 UniProxy、Tidalab 和 V2 节点报告到队列。已过期但仍归属该节点组的尾段流量可以报送。[旧入口](panel/app/Services/UserService.php) |
| P1 | 独立安装器在新进程可能已写状态后仍会自动启动旧程序。将准备步骤提前，开始新程序后失败则尝试停止并保留现场供恢复。 | 核对退出 trap 的新旧状态和备份路径。[安装器](install.sh) |
| P1 | 两套默认 sing-box 订阅不同程度依赖上游已移除字段，Go 还生成了不支持的 XHTTP 出站。Go 生成器采用类型化 DNS 和规则集。面板按可识别版本转换默认模板，保留自定义模板。 | 核对锁定版解析器、模板选择及 XHTTP 过滤。真实客户端导入待验收。[Go 订阅](internal/subscription/singbox_profiles.go) · [面板订阅](panel/app/Protocols/SingBox.php) · [上游迁移](https://sing-box.sagernet.org/migration/) |
| P1 | 独立节点订阅使用硬编码目录，重复重载且可能把链接凭据写入访问日志。Nginx 配置一次生成，订阅路径受限并禁止缓存及请求日志。 | 检查配置路径传递、正则、日志与重载顺序。[Nginx 模板](internal/nginx/template.go) · [配置事务](internal/nginx/manager.go) |
| P2 | 自定义 API 前缀下委派管理员的白名单和审计动作解析使用默认前缀。注册路由、RBAC 和审计复用同一前缀来源。设备、节点、计量与总览路由也共用 Web 管理路径。 | 核对默认与自定义 URI，并保留角色原许可列表。[授权](panel/app/Services/Auth/AdminAccess.php) · [操作日志](panel/app/Http/Middleware/RequestLog.php) |
| P2 | 待付款和待开通订单不占套餐容量，从而超售。按用户合并有效套餐与待完成订单，流量重置不占席位。 | 核对用户和管理员下单均在套餐锁内校验，已占席用户续费不重复计数。[当前私用版](docs/NON_COMMERCIAL_ARCHITECTURE.md) |
| P2 | 订单状态查询与取消把未验证的订单号交给查询构造器。查询、详情、付款与取消统一限制为最多 36 字符的订单号。 | 对照订单字段长度，保留账号归属条件与取消行锁。[当前私用版](docs/NON_COMMERCIAL_ARCHITECTURE.md) |
| P2 | 旧订阅客户端指定未知类型或使用 `hysteria2` 时，空筛选集合被当作返回所有节点。空集合保持为空，Hysteria 2 按版本识别。 | 核对服务端节点类型、协议版本与旧 `types` 参数。[客户端订阅](panel/app/Http/Controllers/V1/Client/ClientController.php) |
| P2 | 旧节点用户统计作业中途失败会重复入账已写入部分。每个统计块使用同一事务。 | 核对失败传播与整块回滚。完整提交后队列重投仍可能重复统计。[统计作业](panel/app/Jobs/StatUserJob.php) |
| P1 | 旧节点账号计费作业失败时，同一批次可能只给部分账号入账。按账号 ID 顺序加锁，每个计费块使用同一事务。 | 核对失败传播与整块回滚。队列与旧接口仍存在整批重放边界。[计费作业](panel/app/Jobs/TrafficFetchJob.php) |
| P2 | 兼容礼品码被写入日志、随机源不足。改用密码学随机字节，校验与兑换限速，日志用内部编号。 | 核对新码最长 30 字符，原列及请求允许 32 字符。现有码仍可用。[当前私用版](docs/NON_COMMERCIAL_ARCHITECTURE.md) |
| P2 | 旧核心备份不可执行或备份失败仍继续更新。改为原子备份，失败恢复可执行程序，复制与配置目录失败向上传播。 | 核对旧核心与托管核心入口分离。[核心更新](internal/core/manager.go) |
| P2 | GeoData 下载成功后即使核心重启失败也会反馈更新成功。返回真实重启错误。 | 核对 CLI 和菜单读取返回值。[GeoData](internal/core/geodata.go) |
| P2 | 第三方验证码加载失败后，管理端登录无法在页面内重试。显示出错原因、重试和加载反馈。 | 核对失败、清空、重新加载及旧回调生命周期，无输出类型检查通过。[登录](panel/frontend/admin/main.tsx) |
| P2 | 切换配置分类无提示丢弃草稿。切换前确认，保存时暂禁切换。 | 核对草稿与提交状态分支。[系统设置](panel/frontend/admin/settings/system.tsx) |
| P2 | 面板构建审阅要求单个 x64 runner 构建两种架构，但未建立 ARM 仿真。按架构使用原生 runner，工作流仍只构建审阅。 | 对照 [GitHub 托管 runner](https://docs.github.com/en/actions/reference/runners/github-hosted-runners) 和 Dockerfile 的目标架构步骤。[工作流](.github/workflows/manual-panel-build.yml) |
| P2 | 构建与发布验证的 Action 引用使用可变的主版本标签，部分 checkout 会保留 Git 凭据。固定官方引用解析出的提交并关闭 checkout 凭据保留。 | 核对官方标签到提交的映射及工作流引用。[发布验证](.github/workflows/release.yml) |
| P3 | 个人订阅目录失败时，凭证选择器与刷新一起消失。保留操作入口并显示具体加载状态。 | 核对目录失败和设备选择状态，无输出类型检查通过。[个人中心](panel/resources/views/portal/subscriptions.blade.php) |
| P3 | 管理员账号详情对速率回执作了过时描述。文案以托管节点有效回执为准，缺失结果保持未知。 | 与同页策略回执和能力说明比对。[账号详情](panel/frontend/admin/main.tsx) |
| P3 | 旧主题三个客户端图标实际为 WebP 或 JPEG，文件名和静态响应类型却指向 PNG。统一转为 PNG，保留既有 URL。 | 核对文件头和转换前后像素尺寸。[历史主题图标](panel/theme/v2board/assets/images/icon) |

保留的已知限制见 [全项目审查记录](docs/FULL_PROJECT_REVIEW.md#本次未闭环项)。历史知识库表、原工单兼容 API、原支付数据和部署脚本的非相关修改继续保留。清理了无调用的 Go 订阅构造器、旧 Nginx 两段式订阅配置、已由订单服务接管的控制器逻辑、sing-box 空路由处理与未使用 React 导入。合并旧周期转换实现并保留两个现有调用入口。移除未安装工具的 Scribe 配置、过时的用户样本生成器，以及仅由样本生成器引用的 Faker 开发依赖、类映射和配置。生产管理员和数据库初始化继续使用原入口。

### 最终运维复查

本次追加确认 12 项源码问题，共 7 项 P1、5 项 P2。表内均已修正源码。工具链和版本锁继续使用前轮本地工作区，独立并行复核使用三名 Terra，只读检查。下方原有记录继续保留。

| 级别 | 问题与处理 | 源码 |
| --- | --- | --- |
| P1 | 曾只比对核心上游提交。现在封住项目提交、两类补丁、Go 版本、FlowCore 源码与协议、程序及源码包摘要。Release 校验要求对应 Tag 源码和节点 Go VCS 信息。 | [核心来源](scripts/flow-core-provenance.sh) · [发布验证](.github/workflows/release.yml) |
| P1 | 备份缺少迁移与账本版本。增加 MySQL 版本、已应用迁移、面板 ACK 水位、离线 WAL 水位和核心摘要，纳入同一封存清单。 | [面板备份](deploy/panel-ops.sh) · [节点备份](deploy/node-ops.sh) |
| P1 | 子挂载可被归档跳过，改用外置存储时可能备份闲置数据库。托管路径缺少完整覆盖时退出，保留手工协调恢复流程。 | [挂载与归档](deploy/vps.sh) · [存储核对](deploy/panel-ops.sh) |
| P1 | 恢复在节点停止失败时仍可能替换文件，首次接管也可能在新 WAL 写入后自动回退，未完成事务还会阻塞暂存恢复点。现在停止失败即保留现场，迁移或 WAL 写入要求独立恢复命令确认兼容性，暂存恢复点可在故障期间执行。 | [恢复事务](deploy/vps.sh) |
| P1 | 独立安装器和旧菜单可替换源码部署工件，核心停机失败后仍可能卸载。入口使用同一内核锁，按活动部署范围限制，停止失败保留原文件。 | [安装器](install.sh) · [核心维护](internal/core/maintenance.go) |
| P1 | 租约迁移遇到 MySQL 部分 DDL 生效，重试可能卡在重复列或索引。各步骤检查已有结构后继续。 | [迁移](panel/database/migrations/2026_12_02_000033_preserve_acknowledged_flow_leases.php) |
| P1 | 旧 Docker Engine 的回环端口存在同网段可达风险。托管面板的安装、启动及恢复检查已修复版本下限。 | [面板预检](deploy/panel-ops.sh) · [Docker 公告](https://docs.docker.com/engine/release-notes/28/) |
| P2 | 失败构建诊断随临时目录丢失。现在将限长记录保留在 root 私有日志目录。 | [故障日志](deploy/vps.sh) |
| P2 | 修复 WAL 尾行后继续使用文件前缺少同步。现在先持久化截断，再继续恢复；离线检查只读取和验证。 | [WAL 回放](flowcore/journal.go) |
| P2 | 首次初始化恢复只确认管理员用户名存在。现在同时校验原密码，保留原密码哈希。 | [管理员恢复](deploy/panel-ops.sh) |
| P2 | 从其他页面返回订阅时可能复用过期链接或二维码。进入订阅页时重新获取目录并清除旧凭证展示。 | [Vue](panel/resources/views/portal/subscriptions.blade.php) |
| P2 | React 用户详情切换时可保留上一查询错误。新请求开始时清理旧错误。 | [React](panel/frontend/admin/main.tsx) |

仍待实际验收的边界包括容器／基础镜像、第三方插件、存量数据库及外部存储、断电持久性和多节点恢复。没有新工件 SHA256。本次使用 [隔离 VPS 验收手册](docs/VPS_ACCEPTANCE.md) 跟踪后续执行证据。

### 前轮工作区已含修复

| 优先级 | 发现与修复 | 源码入口 |
| --- | --- | --- |
| P0／安全 | 旧节点 HTTP 管理接口增加生产 HTTPS、节点类型匹配、参数边界及共享密钥的时序安全比较。旧 WebSocket 缩小默认监听范围、限制消息大小并修复同节点重连覆盖在线状态的问题。配置、支付凭据和例外信息收紧审计及日志字段。 | [节点中间件](panel/app/Http/Middleware/Server.php)、[WebSocket](panel/app/Console/Commands/NodeWebSocketServer.php)、[审计日志](panel/app/Http/Middleware/RequestLog.php) |
| P0／交付安全 | 静态站点归档先在私有目录校验，再替换安装内容。只接收有大小上限的 HTTPS ZIP，拒绝越界路径、特殊文件及符号链接。发布工作流使用带安全补丁的 Go 版本和固定核心摘要。 | [模板安装](internal/nginx/fakesite.go)、[核心构建脚本](scripts/build-flow-core.sh)、[核心版本锁](cores/versions.tsv) |
| P1／流量和预算 | TCP 可按最后的可用配额缩短写入。UDP 整包预留。确定短写退回速率和预算，等待中的预留与已接受计量分别处理。来源不明的写入结果进入不确定账本。修复 Xray XUDP 迁移期间的句柄注册时序。 | [预算与计量](flowcore/engine.go)、[Xray](cores/xray.patch)、[sing-box](cores/sing-box.patch) |
| P1／WAL | 新流水记录加入校验，保留对旧记录的读取。核对恢复、活动意向、序号与 ACK 边界。128 个槽各最多 64 KiB，因此一次崩溃在完整 WAL 和可靠 fsync 的前提下至多留下 8 MiB 未确认的在途写入。 | [WAL](flowcore/journal.go)、[故障边界](flowcore/README.md) |
| P1／节点应用 | 正常退出等待同步和签名工作线程，然后保存流量。分离租约刷新和 WAL 上报。凭证回执检查当前 Unix socket 进程、日志和策略代次。核心配置先校验再重启，失败时恢复文件及已接触的服务状态。 | [节点退出](cmd/vasmax/main.go)、[租约与上报](internal/nodeheartbeat/flow.go)、[配置回滚](internal/core/manager.go) |
| P1／面板与数据库 | 记录已确认的策略与租约到期时间，新的待确认版本不覆盖现有租约的有效性。严格设备订阅要求同节点存在有效的账号和设备租约。配置回执使用原下发模式。节点管理减少父节点、权限组的逐行查询，并处理复制目标不存在的情况。 | [租约](panel/app/Services/VasmaX/FlowPolicy.php)、[迁移](panel/database/migrations/2026_12_02_000033_preserve_acknowledged_flow_leases.php)、[配置回执](panel/app/Http/Controllers/V2/Server/VasmaXDesiredStateController.php) |
| P1／历史账务 | 上轮订单开通与相应流量重置共用事务。私用版已停止订单补偿，独立的订阅流量重置和日历边界处理继续使用。 | [当前私用版](docs/NON_COMMERCIAL_ARCHITECTURE.md) · [流量重置](panel/app/Services/TrafficResetService.php) |
| P1／订阅 | 订阅目录显式返回无可用节点，生产链接使用经过验证的 HTTPS 配置。使用正确的受控 SOCKS 用户名和设备凭证。部分序列化器补齐 IPv6 地址括号处理。 | [目录](panel/app/Services/SubscriptionCatalog.php)、[客户端导出](panel/app/Http/Controllers/V1/Client/ClientController.php)、[格式与状态](panel/docs/vasmax/subscription-center.md) |
| P1／历史接口 | V2 客户端配置和版本查询复用已存在的控制器。补齐公告更新、邀请人设置和统计排行的路由处理。已登录用户仅能读取已发布公告，响应禁止缓存。 | [V2 客户端路由](panel/app/Http/Routes/V2/ClientRoute.php)、[公告](panel/app/Http/Controllers/V2/Admin/NoticeController.php)、[用户](panel/app/Http/Controllers/V2/Admin/UserController.php)、[统计](panel/app/Http/Controllers/V2/Admin/StatController.php) |
| P1–P2／管理端 | 查询代次和取消逻辑处理账号详情、列表及域名分页，编辑提交绑定打开时的目标账号。改进导航、反馈和键盘可访问性。 | [React 管理端](panel/frontend/admin/main.tsx)、[管理端样式](panel/frontend/admin/admin.css) |
| P1–P2／个人中心 | 区分业务拒绝和失效会话，清理账号及订阅数据。创建设备的重试沿用幂等键，按实际请求结果刷新和反馈。优化窄屏订阅及设备操作。 | [Vue 个人中心](panel/resources/views/portal/subscriptions.blade.php)、[个人中心样式](panel/frontend/portal/portal.css) |
| P2／部署 | Compose 调整停止宽限并为新卷提供 AOF 样例。旧 Redis 实例保留原配置，按在线转换说明迁移。安装更新先检查 systemd 服务是否处于稳定状态。 | [部署与恢复](deploy/README.md)、[安装器](install.sh) |


源码部署新增 [VPS 操作说明](deploy/VPS.md) 和 [全项目审查](docs/FULL_PROJECT_REVIEW.md)。程序回退依赖当前数据库与 WAL 仍兼容；迁移或新 WAL 写入后由人工确认，恢复命令只暂存校验过的数据恢复点。

## 历史功能与验证边界

- React 已接入用户、设备、套餐、订单、支付、订阅、节点、在线连接、域名审计、流量、插件、管理员、系统设置与操作记录。公告在 React 管理端维护，在 Vue 账户中心阅读。知识库页面与接口已移除，原数据库表保留。优惠券和礼品卡继续由原 API 提供。
- Naive 仍只有托管账号级控制，原版核心和未接入入站的覆盖范围、UDP 写失败的不确定计量、域名 UNKNOWN 条件见 [能力矩阵](docs/CAPABILITIES.md)。
- 上游商业流程保留历史数据，现版本已移除结算执行。 [数据兼容](docs/NON_COMMERCIAL_ARCHITECTURE.md)
- WAL 吞吐受每次写入的同步磁盘 I/O 与面板逐条收据制约。连续队列积压可能暂停转发，收据持续增长需要容量评估。现有跨文件配置恢复覆盖进程报告失败的路径，整机突然中断仍需按备份恢复流程处理。
- 旧统计服务仍会放开 PHP 内存限制，批量统计任务与历史用量查询需要在真实数据量下分析内存、索引和执行计划。
- 留待运行验收的项目包括首次部署和增量迁移、真实支付与重试、浏览器和读屏、协议握手、TCP/UDP 并发和跨节点预算、节点重启以及断电恢复、IPv4/IPv6 与 TLS 可达性。此次未运行测试、项目构建、服务、迁移、浏览器、核心或生产操作。

## 依赖静态复查

全仓复查更新为 Composer 128 个、npm 242 个和发布入口加载的 Go 168 个模块版本，均无 OSV 匹配。三套 Go 模块解析后的 528 个版本中，26 个命中 83 条匹配，涉及 70 个不同公告 ID。实际命中版本均未进入本次发布入口的包依赖范围。 [依赖与静态检查明细](docs/AUDIT_COVERAGE.md)

### 前次依赖基线

本轮重查 Composer 129 个和 npm 242 个锁定版本，均无 OSV 匹配。Linux amd64／arm64 的节点及核心按发布入口和标签解析，167 个外部模块版本无匹配。扩大到 525 个 Go 模块版本后，26 个版本产生 83 条匹配，去重后是 70 个公告 ID。Xray 和 sing-box 的锁定标签及提交单独查询，均无匹配。以上范围按包加载和版本选择判断，成品链接符号、系统包及 OCI 镜像仍待复核。 [OSV 批量查询说明](https://google.github.io/osv.dev/post-v1-querybatch/)

| 完整图命中 | 传递来源与触发边界 |
| --- | --- |
| Xray 的 containerd、cilium/ebpf | gVisor 及相关模块声明。命中版本的运行时和 BTF 包未进入当前 Linux 构建的包图。引入不同内核集成、容器或 eBPF 入口时重新判断。 |
| sing-box 的 etcd、Prometheus、pgx、AWS SDK v1、旧 Gorilla WebSocket、OTLP exporter | 证书透明度模块的声明链。etcd 服务端、Prometheus 服务端、pgx 协议及这些 exporter 的命中版本均未选入。新管理服务、数据库或监控入口需重新映射。 |
| sing-box 的 jsonparser、AWS eventstream | Anthropic SDK 的声明边，命中版本未被当前包图加载。新增使用对应 SDK 子包的入口时重新核对。 |
| circl、cilium/ebpf、Gorilla CSRF、x/image | 来自部分 sing 协议模块及 Tailscale。发布标签含 Tailscale，命中的包版本仍未选入。调整标签或引入对应包时重新评估。 |
| OTel 核心、SDK 和 trace，Goldmark | gRPC 和 Go 工具模块的依赖声明。当前发布入口不加载这些命中版本。启用其它遥测组件或编译文档工具时重新检查。 |
| Brotli、Go JOSE、Gorilla WebSocket 的跨核心版本差异 | Brotli 的 1.2.3 来自 Xray 的 REALITY 声明，实际选入版本为 sing-box 的 1.2.7。Go JOSE 的 4.1.4 未进入 Xray 发布图，sing-box 4.1.9 没有匹配。旧 Gorilla WebSocket 1.5.1 未进入 sing-box 发布图，Xray 实际选入的独立版本没有匹配。 |

此次保留这些传递锁版本，避免给现有发布入口引入额外版本变化。Go 标准库另行检查，节点最低支持版本为 1.26.11，专用核心工具链固定为 1.26.11 和 1.27.4。本机静态 Go 包分析工具版本为 1.27.1。历史管理资源中曾出现的 DOMPurify 3.2.7 未进入交付。[Go 维护版本](https://go.dev/doc/devel/release) · [DOMPurify 公告](https://github.com/advisories/GHSA-v2wj-7wpq-c8vv)

## 私用候选版静态复查

| 编号 | 级别 | 根因与修复 | 静态复核 |
| --- | --- | --- | --- |
| V2-301 | P1 | 旧用户更新接受角色字段，并允许管理员在通用表单中修改其他管理员的身份。角色改为专用管理入口，兼容账号更新限制目标，用户名和邮箱更新使旧会话失效。 | 核对请求校验、事务、会话版本与管理员权限。[账号维护](panel/app/Http/Controllers/V2/Admin/UserController.php) |
| V2-302 | P1 | 全局密保卡设置与个人停用、角色授权分别写入，可能造成登录锁定。三项操作使用同一锁和数据库配置，并在页面显示真实限制。 | 核对角色授权、密保卡状态、验证码配置与登录同源判定。受限管理员可在个人安全页登记自己的卡片。卡片生成、查看和停用要求再次验证当前密码。[密保卡策略](panel/app/Services/Auth/SecurityCardGuard.php) |
| V2-303 | P1 | 网关、商业订单、返佣、兑换和工单仍残留运行代码，首页旧主题也可显示购买界面。清理代码、依赖和旧页面入口，旧通知返回 410。 | 核对映射的控制器、插件类型、调度与锁文件。历史迁移及数据保留。[私用边界](docs/NON_COMMERCIAL_ARCHITECTURE.md) |
| V2-304 | P1 | 节点回退快照复用固定文件名，复制中断可能破坏前一份。新快照独立落盘，先准备替换件再移动当前路径，核心文件分块复制。 | 核对清单持久化顺序、错误返回和两个旧目录的保留情形。现场服务一致性待实机验收。[快照管理](internal/rollback/manager.go) |
| V2-305 | P1 | 自动订阅选择缺少客户端可导出能力过滤，部分 Hysteria、TLS、传输和 IPv6 字段生成有误。统一过滤并修复对应格式。 | 核对设备凭证、格式资格和协议序列化；客户端导入待验收。[订阅入口](panel/app/Http/Controllers/V1/Client/ClientController.php) |
| V2-306 | P1 | 自动防火墙操作可能触及共享规则或吞掉回滚错误。仅操作能确认归属的 iptables 规则，UFW 和 firewalld 交由管理员操作。 | 核对规则归属、原规则处理、错误退出和文档。[防火墙管理](internal/firewall/manager.go) |
| V2-307 | P1 | 邮件登录引用缺失模板及旧主题 URL。使用现存模板和 Vue 确认操作，通过请求体交换一次性验证码。 | 核对旧链接兼容、密码状态和公开注册拒绝。邮件投递和浏览器未运行。[邮件登录](panel/app/Services/Auth/MailLinkService.php) |
| V2-308 | P1 | 证书工具把外部邮箱插值到 Shell 命令。改用参数传入并传播管道失败。 | 核对调用参数和执行路径，未调用证书工具。[TLS 菜单](internal/menu/tls.go) |
| V2-309 | P2 | 访问策略缺少周期额度、连接上限与有效期默认值。增量字段接入编辑、建号和账号租约数据。 | 核对迁移、字段类型和帐户覆盖规则，既有账号原值保留。[访问策略模型](panel/app/Models/Plan.php) |
| V2-310 | P2 | 面板 Worker 随高并发默认值启动，VPS 缺少轻量档位。增加资源档位、日志轮换与预导入面板镜像校验。 | 核对 Compose、Supervisor、Horizon、可导入镜像的架构和提交标签。[低配配置](docs/LOW_RESOURCE_VPS.md) |
| V2-311 | P2 | 旧统计把心跳或无记录当作在线、流量已知。改用实时库存和聚合缺失值，并限制旧查询及重置历史分页。 | 核对连接覆盖与统计接口的字段返回。[统计接口](panel/app/Http/Controllers/V2/Admin/StatController.php) |
| V2-312 | P2 | 算术验证码生成边界可能产生无效范围，挑战消费存在重叠窗口。修复边界并按挑战加锁。 | 核对验证码生成和 Redis 消费。[验证码控制器](panel/app/Http/Controllers/V2/LocalCaptchaController.php) |
| V2-313 | P2 | 兼容面板恢复清单含误入的 shell 参数，路由配置解析失败后可能覆盖旧数据。修复恢复清单并终止不安全读写。 | 核对 shell 语法、归档输入与 Go 路由读写。[VPS 恢复](deploy/vps.sh) · [路由管理](internal/route/manager.go) |
| V2-314 | P2 | 旧节点 API 默认会宣告未启动的 WebSocket。默认关闭并让配置页与协议一致。 | 核对握手返回、配置写入及部署默认。[旧握手](panel/app/Http/Controllers/V2/Server/ServerController.php) |
| V2-315 | P2 | 闲置管理路径仍分配连接结果切片，空闲代理会参与每秒额外的内存分配。只收集可能超连接上限的组，并让节点快照轮询有界可配。 | 保持 40 秒在线有效期和 5 秒 WAL 上报，检查 Linux 包图。[核心控制](flowcore/control.go) |
| V2-316 | P2 | 定时任务存在重复发提醒、并发心跳覆盖及备份全量读入内存。采用原子入队标记、条件更新和私有流式备份。 | 核对异常反馈、分块操作和 PHP 语法。[邮件服务](panel/app/Services/MailService.php) · [数据库备份](panel/app/Console/Commands/BackupDatabase.php) |
| V2-317 | P3 | 手机操作区点击目标偏小，二维码依赖首屏加载。增大触控高度，二维码按需加载，更新策略和未知状态文案。 | React 与 Vue 无输出类型检查，实际浏览器布局待验收。[账户中心](panel/resources/views/portal/subscriptions.blade.php) |
| V2-318 | P1 | 读取终端流量菜单时会生成 Stats 配置并重启核心。监控只读，错误单独显示，TCP 进程套接字与账号在线连接分开。 | 核对只读进程命令、超时和结果标识。[终端监控](internal/menu/monitor.go) |
| V2-319 | P2 | 自动订阅用复制节点提供额度说明，旧 App 配置忽略序列化器资格。移除重复节点，旧 App 复用订阅筛选及真实凭据。 | 核对通用和特定格式的返回，客户端尚未导入。[旧客户端配置](panel/app/Http/Controllers/V1/Client/AppController.php) |
| V2-320 | P2 | 旧邮件通知接受任意类型且直接输出 HTML，插件辅助缓存写入解密配置，验证码服务未检查非字符串输入。收紧输入和缓存边界。 | 核对模板、认证输入和 Redis 写入路径。[邮件校验](panel/app/Http/Requests/Admin/UserSendMail.php) · [插件配置](panel/app/Traits/HasPluginConfig.php) |
| V2-321 | P2 | 历史节点排行按日期选节点，却汇总全部日期的流量。筛选与聚合共用周期并预加载父节点。 | 核对 Eloquent 聚合和 UTC／面板时区边界。[历史统计](panel/app/Services/StatisticalService.php) |
| V2-322 | P1 | 历史数据库转换可误作用于已采用私用版账号结构的库，子命令失败后还可能显示成功。拒绝对已迁移结构执行旧转换，传播失败且说明 DDL 的恢复边界。 | 核对版本分支、迁移入口、失败状态和 PHP 语法。未操作数据库。[历史转换命令](panel/app/Console/Commands/MigrateFromV2b.php) |

其他源码边界及未闭环范围见 [全项目审查](docs/FULL_PROJECT_REVIEW.md)。
