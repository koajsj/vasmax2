# VasmaX2 本地源码审计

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
| R2-P2-03 | 邀请码的用户字段绕过了历史可见性开关。默认响应撤去无条件的用户字段。 | 核对资源转换与原条件分支。 [邀请码资源](panel/app/Http/Resources/InviteCodeResource.php) |
| R2-P2-04 | 管理面板调试组件可能因部署配置错误在生产环境开启。生产环境固定关闭。 | 核对环境判定与原有非生产配置。 [调试配置](panel/config/debugbar.php) |
| R2-P2-05 | 用户节点目录的缓存键只基于节点缓存标识，请求用子串判断验证标记。用实际响应生成 ETag，按 HTTP 语义核对，并将缓存范围限制为当前用户。 | 核对用户授权、资源字段、200／304 和缓存响应头。 [用户节点目录](panel/app/Http/Controllers/V1/User/ServerController.php) |
| R2-P2-06 | Nginx 重定向直接拼接配置，旧标记删除假定文件尾部有换行。约束路径和目标 URL、复用标记定位，配置重载失败时恢复原内容并报告失败。 | 核对同路径替换和删除、模式保留和 URL 日志脱敏。 [重定向管理](internal/nginx/redirect.go) |
| R2-P2-07 | 路由筛除空值后保留稀疏数组，返回 JSON 对象时 Go 拒绝解析列表。管理员提交无效路由或分组 ID 也可能报内部错误。写入时验证字段，读取旧路由时重新编排数组索引。 | 对照数据库文本长度、管理接口的请求参数和 Go `[]string` 接口。 [路由写入](panel/app/Http/Controllers/V2/Admin/Server/RouteController.php) · [节点路由下发](panel/app/Services/ServerService.php) |
| R2-P3-01 | 旧清零计数器、通用过滤 Trait、被当前验证器取代的注册和账务表单类，以及 Telegram 未接入的空解绑方法已经失去调用点。 | 搜索生产路由、动态映射、调用及模型引用，保留禁用注册的兼容入口、旧 Telegram 实际功能和历史迁移。 [注册服务](panel/app/Services/Auth/RegisterService.php) |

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
| P1 | 尚可收款的网关订单在旧版本可能被主动或自动取消。上轮增加了绑定渠道状态和取消检查，私用版已退出该流程。 | 核对历史订单源码与当前队列边界。[订单服务](panel/app/Services/OrderService.php) · [私用版](panel/docs/vasmax/billing.md) |
| P1 | 旧节点流量接受负数及越组账户。四种兼容入口共用整数、长度、用户组与协议权限校验，再派发统计和计费作业。 | 核对 UniProxy、Tidalab 和 V2 节点报告到队列。已过期但仍归属该节点组的尾段流量可以报送。[旧入口](panel/app/Services/UserService.php) |
| P1 | 独立安装器在新进程可能已写状态后仍会自动启动旧程序。将准备步骤提前，开始新程序后失败则尝试停止并保留现场供恢复。 | 核对退出 trap 的新旧状态和备份路径。[安装器](install.sh) |
| P1 | 两套默认 sing-box 订阅不同程度依赖上游已移除字段，Go 还生成了不支持的 XHTTP 出站。Go 生成器采用类型化 DNS 和规则集。面板按可识别版本转换默认模板，保留自定义模板。 | 核对锁定版解析器、模板选择及 XHTTP 过滤。真实客户端导入待验收。[Go 订阅](internal/subscription/singbox_profiles.go) · [面板订阅](panel/app/Protocols/SingBox.php) · [上游迁移](https://sing-box.sagernet.org/migration/) |
| P1 | 独立节点订阅使用硬编码目录，重复重载且可能把链接凭据写入访问日志。Nginx 配置一次生成，订阅路径受限并禁止缓存及请求日志。 | 检查配置路径传递、正则、日志与重载顺序。[Nginx 模板](internal/nginx/template.go) · [配置事务](internal/nginx/manager.go) |
| P2 | 自定义 API 前缀下委派管理员的白名单和审计动作解析使用默认前缀。注册路由、RBAC 和审计复用同一前缀来源。设备、节点、计量与总览路由也共用 Web 管理路径。 | 核对默认与自定义 URI，并保留角色原许可列表。[授权](panel/app/Services/Auth/AdminAccess.php) · [操作日志](panel/app/Http/Middleware/RequestLog.php) |
| P2 | 待付款和待开通订单不占套餐容量，从而超售。按用户合并有效套餐与待完成订单，流量重置不占席位。 | 核对用户和管理员下单均在套餐锁内校验，已占席用户续费不重复计数。[套餐](panel/app/Services/PlanService.php) |
| P2 | 订单状态查询与取消把未验证的订单号交给查询构造器。查询、详情、付款与取消统一限制为最多 36 字符的订单号。 | 对照订单字段长度，保留账号归属条件与取消行锁。[订单接口](panel/app/Http/Controllers/V1/User/OrderController.php) |
| P2 | 旧订阅客户端指定未知类型或使用 `hysteria2` 时，空筛选集合被当作返回所有节点。空集合保持为空，Hysteria 2 按版本识别。 | 核对服务端节点类型、协议版本与旧 `types` 参数。[客户端订阅](panel/app/Http/Controllers/V1/Client/ClientController.php) |
| P2 | 旧节点用户统计作业中途失败会重复入账已写入部分。每个统计块使用同一事务。 | 核对失败传播与整块回滚。完整提交后队列重投仍可能重复统计。[统计作业](panel/app/Jobs/StatUserJob.php) |
| P1 | 旧节点账号计费作业失败时，同一批次可能只给部分账号入账。按账号 ID 顺序加锁，每个计费块使用同一事务。 | 核对失败传播与整块回滚。队列与旧接口仍存在整批重放边界。[计费作业](panel/app/Jobs/TrafficFetchJob.php) |
| P2 | 兼容礼品码被写入日志、随机源不足。改用密码学随机字节，校验与兑换限速，日志用内部编号。 | 核对新码最长 30 字符，原列及请求允许 32 字符。现有码仍可用。[兼容模型](panel/app/Models/GiftCardCode.php) · [日志入口](panel/app/Http/Controllers/V1/User/GiftCardController.php) |
| P2 | 旧核心备份不可执行或备份失败仍继续更新。改为原子备份，失败恢复可执行程序，复制与配置目录失败向上传播。 | 核对旧核心与托管核心入口分离。[核心更新](internal/core/manager.go) |
| P2 | GeoData 下载成功后即使核心重启失败也会反馈更新成功。返回真实重启错误。 | 核对 CLI 和菜单读取返回值。[GeoData](internal/core/geodata.go) |
| P2 | 第三方验证码加载失败后，管理端登录无法在页面内重试。显示出错原因、重试和加载反馈。 | 核对失败、清空、重新加载及旧回调生命周期，无输出类型检查通过。[登录](panel/frontend/admin/main.tsx) |
| P2 | 切换配置分类无提示丢弃草稿。切换前确认，保存时暂禁切换。 | 核对草稿与提交状态分支。[系统设置](panel/frontend/admin/settings/system.tsx) |
| P2 | 面板构建审阅要求单个 x64 runner 构建两种架构，但未建立 ARM 仿真。按架构使用原生 runner，工作流仍只构建审阅。 | 对照 [GitHub 托管 runner](https://docs.github.com/en/actions/reference/runners/github-hosted-runners) 和 Dockerfile 的目标架构步骤。[工作流](.github/workflows/manual-panel-build.yml) |
| P2 | 构建与发布验证的 Action 引用使用可变的主版本标签，部分 checkout 会保留 Git 凭据。固定官方引用解析出的提交并关闭 checkout 凭据保留。 | 核对官方标签到提交的映射及工作流引用。[发布验证](.github/workflows/release.yml) |
| P3 | 个人订阅目录失败时，凭证选择器与刷新一起消失。保留操作入口并显示具体加载状态。 | 核对目录失败和设备选择状态，无输出类型检查通过。[个人中心](panel/frontend/user/App.vue) |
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
| P2 | 从其他页面返回订阅时可能复用过期链接或二维码。进入订阅页时重新获取目录并清除旧凭证展示。 | [Vue](panel/frontend/user/App.vue) |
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
| P1／历史账务 | 上轮订单开通与相应流量重置共用事务。私用版已停止订单补偿，独立的订阅流量重置和日历边界处理继续使用。 | [历史订单](panel/app/Services/OrderService.php) · [流量重置](panel/app/Services/TrafficResetService.php) |
| P1／订阅 | 订阅目录显式返回无可用节点，生产链接使用经过验证的 HTTPS 配置。使用正确的受控 SOCKS 用户名和设备凭证。部分序列化器补齐 IPv6 地址括号处理。 | [目录](panel/app/Services/SubscriptionCatalog.php)、[客户端导出](panel/app/Http/Controllers/V1/Client/ClientController.php)、[格式与状态](panel/docs/vasmax/subscription-center.md) |
| P1／历史接口 | V2 客户端配置和版本查询复用已存在的控制器。补齐公告更新、邀请人设置和统计排行的路由处理。已登录用户仅能读取已发布公告，响应禁止缓存。 | [V2 客户端路由](panel/app/Http/Routes/V2/ClientRoute.php)、[公告](panel/app/Http/Controllers/V2/Admin/NoticeController.php)、[用户](panel/app/Http/Controllers/V2/Admin/UserController.php)、[统计](panel/app/Http/Controllers/V2/Admin/StatController.php) |
| P1–P2／管理端 | 查询代次和取消逻辑处理账号详情、列表及域名分页，编辑提交绑定打开时的目标账号。改进导航、反馈和键盘可访问性。 | [React 管理端](panel/frontend/admin/main.tsx)、[管理端样式](panel/frontend/admin/admin.css) |
| P1–P2／个人中心 | 区分业务拒绝和失效会话，清理账号及订阅数据。创建设备的重试沿用幂等键，按实际请求结果刷新和反馈。优化窄屏订阅及设备操作。 | [Vue 个人中心](panel/frontend/user/App.vue)、[个人中心样式](panel/frontend/user/user.css) |
| P2／部署 | Compose 调整停止宽限并为新卷提供 AOF 样例。旧 Redis 实例保留原配置，按在线转换说明迁移。安装更新先检查 systemd 服务是否处于稳定状态。 | [部署与恢复](deploy/README.md)、[安装器](install.sh) |


源码部署新增 [VPS 操作说明](deploy/VPS.md) 和 [全项目审查](docs/FULL_PROJECT_REVIEW.md)。程序回退依赖当前数据库与 WAL 仍兼容；迁移或新 WAL 写入后由人工确认，恢复命令只暂存校验过的数据恢复点。

## 历史功能与验证边界

- React 已接入用户、设备、套餐、订单、支付、订阅、节点、在线连接、域名审计、流量、插件、管理员、系统设置与操作记录。公告在 React 管理端维护，在 Vue 账户中心阅读。知识库页面与接口已移除，原数据库表保留。优惠券和礼品卡继续由原 API 提供。
- Naive 仍只有托管账号级控制，原版核心和未接入入站的覆盖范围、UDP 写失败的不确定计量、域名 UNKNOWN 条件见 [能力矩阵](docs/CAPABILITIES.md)。
- 部分存量渠道通过签名通知结算，金额或币种完整性取决于该渠道提供的已签名字段。MGate 无金额时的兼容路径、实际网关回调及对账边界见 [支付说明](panel/docs/vasmax/billing.md)。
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
