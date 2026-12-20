# 低配 VPS 配置

节点地址探测只解析短响应，设备遥测每批构建一次可用节点集合。面板独立备份使用转储工具直接写文件或有限内存流式落盘，低配环境所需 I/O 时间仍需按实际数据量评估。 [备份说明](../deploy/VPS.md#备份恢复和回滚)

1 GiB 机器建议仅运行节点。新装托管面板和同机模式的 Low、Custom 至少需要 1792 MiB 总内存和 1408 MiB 可用内存，Standard 要求至少 2 核、2816 MiB 总内存和 2304 MiB 可用内存。2 GiB 自动选 Low。门槛仅用于首装前筛查，不能保证构建或运行峰值。最低 CPU、内存和可承载流量须在目标机实测。保留宿主服务余量，并核对负载峰值、磁盘同步延迟、协议、历史数据和容器版本。

| 部署模式 | 常驻组件 |
| --- | --- |
| 节点 | VasmaX、目标代理核心及该入站实际使用的反向代理。节点仅保存配置、日志和本地计量流水。 |
| 面板 | Octane、Horizon、Laravel 调度、MySQL、Redis，以及 HTTPS 反向代理。 |
| 同机 | 叠加两组组件与数据磁盘需求。流控 WAL 的两次同步写入会和数据库、Redis 持久化争用磁盘。 |

首次安装可传 `--resource-profile low`、`standard` 或 `custom`。首次安装在内存少于 3 GiB 或 CPU 少于 2 核时默认 Low，其余默认 Standard。仅节点档位用于工件准备，既有节点常驻参数由节点配置管理。同机叠加两组常驻及峰值预算。既有配置没有档位时沿用旧 Worker 设置。面板档位写入托管 `panel.env`，启用或调整需重新创建面板容器，调整数据库参数需在单独维护窗口处理存储容器。备份及更新保留已有配置。 [安装与恢复入口](../deploy/VPS.md)

| 资源 | Low | Standard | Custom |
| --- | --- | --- | --- |
| 面板 CPU / 内存上限 | 0.50 核 / 512 MiB | 0.90 核 / 896 MiB | 手动配置 |
| MySQL CPU / 内存上限 | 0.30 核 / 512 MiB | 0.60 核 / 768 MiB | 手动配置 |
| Redis CPU / 内存上限 | 0.10 核 / 256 MiB | 0.25 核 / 512 MiB | 手动配置 |
| Web 和任务 Worker | 1 / 1，每 250 请求轮换 | 2 / 1，每 500 请求轮换 | `VASMAX_WEB_WORKERS` 1–8、`VASMAX_TASK_WORKERS` 1–4、`VASMAX_WORKER_REQUESTS` 100–999 |
| Horizon | 1 个 Worker，按队列优先顺序消费 | 3 组，合计最多 5 个 Worker | `VASMAX_QUEUE_WORKERS` 1–8，默认 2 |
| MySQL 初始值 | InnoDB buffer 96 MiB，最大连接 32，TempTable RAM 32 MiB | 128 MiB，最大连接 64，TempTable RAM 128 MiB | 默认同 Standard，通过托管环境文件调整 |
| Redis 新建配置 | 私网、AOF、`noeviction`，96 MiB | 私网、AOF、`noeviction`，192 MiB | 初始 192 MiB，维护时可按观测调整 |

托管 Compose 从 `/etc/vasmax2/panel/panel.env` 读取每个容器的可选硬限额。面板使用 `VASMAX_PANEL_CPUS` 和 `VASMAX_PANEL_MEM_LIMIT`，MySQL 使用 `VASMAX_MYSQL_CPUS` 和 `VASMAX_MYSQL_MEM_LIMIT`，Redis 使用 `VASMAX_REDIS_CPUS` 和 `VASMAX_REDIS_MEM_LIMIT`。CPU 以核为单位，支持小数。内存接受 Compose 容量单位，如 `m`。新装 Low 和 Standard 自动写入上表六项。Custom 和旧配置缺项或设为 `0` 时该项不限。Low 三个容器上限合计 1280 MiB，Standard 合计 2176 MiB。上限不预留资源，须额外核对宿主、Docker、代理和构建峰值。

新建托管 MySQL 和 Redis 的健康探测间隔为 10 秒，各连续失败 18 次后标记异常。MySQL 使用面板数据库账号连接指定库并执行 `SELECT 1`，Redis 继续核对 PONG。Compose 首装等待上限仍为 200 秒。探测本身耗时另计，低配机器初始化过慢时应保留数据，核对容器日志和事务状态再续装。

容器创建时应用硬限额。常规升级继续启动已有 MySQL 和 Redis 容器并沿用其设置。为已有存储容器调整限额需单独安排维护，先完成并核对备份。设置限额前按目标机实测给 Redis AOF 写时复制、MySQL 连接与临时表、面板和宿主进程预留内存，避免容器因内存不足被终止。

两个独立面板 Compose 样例都使用同一个 Octane 启动脚本，Web 和 Horizon 使用同一档位。独立面板继续连接外部 MySQL，Redis 持久化取决于样例自己的设置。Custom 的队列进程数越界会使配置加载报错。节点系统状态采样失败时跳过这次状态上报，保留上次有效观测，由普通流量和签名心跳链路独立处理各自的数据。 [队列配置](../panel/config/horizon.php) · [状态采样](../internal/sysinfo/resource.go)

Xray 托管 UDP 命中阻断路由后释放关联与队列。正常转发仍保留写前意向和写后结算的两次同步，减少线程或 CPU 的设置不能代替 WAL 存储延迟和实际吞吐验收。 [计量与恢复](../flowcore/README.md#预写日志和可观测性)

MySQL 的缓冲池和 TempTable RAM 只覆盖部分内存。较低的 TempTable 上限可能增加磁盘 I/O。已有数据库容器沿用自己的配置，缺少新环境值时使用 Compose 的 1 GiB 兼容默认值。Redis 承载队列、会话、锁和缓存，维持 `noeviction`。指定 `maxmemory` 后，触顶写入会失败，队列、锁、缓存或会话可能受影响。维护页显示最近配置和 Redis 实测内存、拒写次数及上次 AOF 重写写时复制开销。缺失观测显示未知。该上限不覆盖复制缓冲、内存碎片和 fork 写时复制，请给 AOF 重写留单独余量，结合宿主可用内存及峰值网络负载一起核对。已配置实例保持原值，存储调整由运维者在独立窗口完成。Compose 日志每文件最多 10 MB、保留 3 份。历史审计保留周期由 `VASMAX_AUDIT_RETENTION_DAYS` 配置。 [MySQL 内部临时表](https://dev.mysql.com/doc/refman/8.4/en/internal-temporary-tables.html)

版本化兼容流量与 FlowCore 通过 MySQL 事务记录批次回执。当前无批次接口也在 MySQL 事务内入账并更新统计，以面板接收时间作近似。旧版本遗留的队列任务仍需在切换前停写、排空并对账。Redis 触顶时仍会影响认证限速、登录会话和队列，其实际表现需在隔离环境验证。 [切换核对步骤](../deploy/VPS.md#备份恢复和回滚)

按表中初始值，Low 的 InnoDB 缓冲池、TempTable RAM 上限和 Redis 数据内存上限三项合计 224 MiB，Standard 为 448 MiB。三项合计只用于对照配置预算。剩余预算应给宿主、MySQL 连接与缓冲、Redis 重写峰值及 PHP 进程，并留出数据增长空间。节点单独观察代理和日志计量峰值。面板分别观察 Octane、任务 Worker、Horizon、MySQL 和 Redis，MySQL 的总占用还包含连接线程与临时表，Redis 的重写开销按实际 AOF 重写记录核对。同机将这两组按同时繁忙计算，并留足备份、系统页缓存和容器构建的空间。对低配机器，优先用预构建工件降低安装时的峰值。

节点设置 `node_heartbeat.connection_poll_seconds` 可将受控快照和断连轮询调整为 5–20 秒，通常默认 10 秒。Low 档同机自动登记默认 20 秒，其他节点可自行调整。使用 20 秒时，面板只把 40 秒内的快照计入在线覆盖。配额续租及 WAL 上报周期不由该设置调整。WAL、队列、在途写入上界和每次 fsync 处理沿用核心规则。 [FlowCore 边界](../flowcore/README.md)

Xray 直连上行的同步写入移到目标 socket 前后，DNS 或最终路由丢弃的 UDP 包不创建转发写入意向。小包和短写仍会影响 WAL I/O，每次写入的两次持久化及并发上界继续生效。没有目标机吞吐或资源占用测量。

受控环境可在可信的独立机器或私有工作流构建面板镜像。在 VPS 预导入同一提交、同一架构的镜像后，指定完整 `--panel-image-id sha256:…` 跳过本机面板构建。运行容器直接使用镜像已打包的静态资源。Blade 在服务端渲染，浏览器仅在二维码操作时加载生成模块。

低配节点的安装工件准备将 Go 并行度限制为 1，其他机器限制为 2。受控部署仍准备两套核心工件以支持切换与回滚，首次只启用所选协议需要的核心。编译峰值与实际常驻资源需在目标机测量。
