# 低配 VPS 配置

节点地址探测只解析短响应，设备遥测每批构建一次可用节点集合。面板独立备份使用转储工具直接写文件或有限内存流式落盘，低配环境所需 I/O 时间仍需按实际数据量评估。 [备份说明](../deploy/VPS.md#备份恢复和回滚)

低配档位以 1 vCPU、1–2 GB 内存为参考。标准档位以 2–4 vCPU、4 GB 及以上为参考。容量取决于流量、磁盘同步延迟、协议、历史数据和容器版本，以上规格尚无实机最低容量结论。

| 部署模式 | 常驻组件 |
| --- | --- |
| 节点 | VasmaX、目标代理核心及该入站实际使用的反向代理。节点仅保存配置、日志和本地计量流水。 |
| 面板 | Octane、Horizon、Laravel 调度、MySQL、Redis，以及 HTTPS 反向代理。 |
| 同机 | 叠加两组组件与数据磁盘需求。流控 WAL 的两次同步写入会和数据库、Redis 持久化争用磁盘。 |

首次安装面板可传 `--resource-profile low`、`standard` 或 `custom`。首次安装在内存少于 3 GiB 或 CPU 少于 2 核时默认 Low，其余默认 Standard。既有配置没有档位时沿用旧 Worker 设置。面板档位写入托管 `panel.env`，启用或调整需重新创建面板容器，调整数据库参数需在单独维护窗口处理存储容器。备份及更新保留已有配置。 [安装与恢复入口](../deploy/VPS.md)

| 资源 | Low | Standard | Custom |
| --- | --- | --- | --- |
| Web 和任务 Worker | 1 / 1，每 250 请求轮换 | 2 / 1，每 500 请求轮换 | `VASMAX_WEB_WORKERS` 1–8、`VASMAX_TASK_WORKERS` 1–4、`VASMAX_WORKER_REQUESTS` 100–999 |
| Horizon | 1 个 Worker，按队列优先顺序消费 | 3 组，合计最多 5 个 Worker | `VASMAX_QUEUE_WORKERS` 1–8，默认 2 |
| MySQL 初始值 | InnoDB buffer 96 MiB，最大连接 32，TempTable RAM 32 MiB | 128 MiB，最大连接 64，TempTable RAM 128 MiB | 默认同 Standard，通过托管环境文件调整 |
| Redis | 私网、AOF、`noeviction` | 私网、AOF、`noeviction` | 同 Standard |

Horizon 与 Octane 分别读取档位。Custom 的队列进程数越界会使配置加载报错。节点系统状态采样失败时跳过这次状态上报，保留上次有效观测，由普通流量和签名心跳链路独立处理各自的数据。 [队列配置](../panel/config/horizon.php) · [状态采样](../internal/sysinfo/resource.go)

Xray 托管 UDP 命中阻断路由后释放关联与队列。正常转发仍保留写前意向和写后结算的两次同步，减少线程或 CPU 的设置不能代替 WAL 存储延迟和实际吞吐验收。 [计量与恢复](../flowcore/README.md#预写日志和可观测性)

MySQL 的缓冲池和 TempTable RAM 只覆盖部分内存。较低的 TempTable 上限可能增加磁盘 I/O。已有数据库容器沿用自己的配置，缺少新环境值时使用 Compose 的 1 GiB 兼容默认值。Redis 承载队列、会话、锁和缓存，维持 `noeviction`。指定 `maxmemory` 后需要处理触顶的写入失败。Compose 日志每文件最多 10 MB、保留 3 份。历史审计保留周期由 `VASMAX_AUDIT_RETENTION_DAYS` 配置。 [MySQL 内部临时表](https://dev.mysql.com/doc/refman/8.4/en/internal-temporary-tables.html)

节点设置 `node_heartbeat.connection_poll_seconds` 可将受控快照和断连轮询调整为 5–20 秒，通常默认 10 秒。Low 档同机自动登记默认 20 秒，其他节点可自行调整。使用 20 秒时，面板只把 40 秒内的快照计入在线覆盖。配额续租及 WAL 上报周期不由该设置调整。WAL、队列、在途写入上界和每次 fsync 处理沿用核心规则。 [FlowCore 边界](../flowcore/README.md)

Xray 直连上行的同步写入移到目标 socket 前后，DNS 或最终路由丢弃的 UDP 包不创建转发写入意向。小包和短写仍会影响 WAL I/O，每次写入的两次持久化及并发上界继续生效。没有目标机吞吐或资源占用测量。

受控环境可在可信的独立机器或私有工作流构建面板镜像。在 VPS 预导入同一提交、同一架构的镜像后，指定完整 `--panel-image-id sha256:…` 跳过本机面板构建。运行容器直接使用镜像已打包的静态资源。Blade 在服务端渲染，浏览器仅在二维码操作时加载生成模块。

低配节点的安装工件准备将 Go 并行度限制为 1，其他机器限制为 2。受控部署仍准备两套核心工件以支持切换与回滚，首次只启用所选协议需要的核心。编译峰值与实际常驻资源需在目标机测量。
