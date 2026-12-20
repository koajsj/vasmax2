# VasmaX2 部署、升级与恢复

Laravel 的独立 `backup:database` 会读取连接实际配置，把 SQL 保存到应用私有存储。完整部署恢复仍使用同一停写窗口内的 MySQL、Redis、配置和节点 WAL 套件。 [VPS 备份与恢复](VPS.md#备份恢复和回滚)

首次在一台 VPS 安装面板和节点，按 [一键安装](../README.md#一键安装)准备 DNS 和端口，在 VPS 拉取公开仓库并启动向导。托管 HTTPS 就绪后登记本机签名节点。完整权限管理员登录后可领取首次设置，查询维护状态及复制服务器命令。 [候选发布说明](../docs/RELEASE_CANDIDATE.md)

这里的命令和配置用于获得部署授权后的维护窗口。本轮仅核对源码和配置，未构建、启动服务、迁移或部署。

如需用统一入口安装或更新 VPS，请先阅读 [Linux VPS 源码安装与维护](VPS.md)。`install.sh vps` 使用锁定的 Monorepo 提交，支持仅节点、仅面板和同机部署。面板模式接入同域名下的用户中心与管理后台。 [网站地址与 HTTPS](../docs/WEB_ACCESS_SETUP.md)

保持 Docker Engine 为受维护版本，并至少使用 28.3.3。面板源码安装器会检查版本和回环监听前提。Docker 网桥及宿主机防火墙需一并验收。 [Docker 回环发布与隔离说明](https://docs.docker.com/engine/network/port-publishing/) · [VPS 验收](../docs/VPS_ACCEPTANCE.md)

托管部署固定构建及首次启动用的 OCI 索引摘要。数据库统计水位、SQL 和 Redis 快照的一致性依赖全部相关写入方停止。面板内置备份只能管理自己的组件。 [镜像来源](../docs/UPSTREAMS.md) · [停写与恢复](VPS.md)

## 部署前

- 从 [VasmaX2 仓库](https://github.com/koajsj/vasmax2) 选择明确的源码修订，记录面板、节点、专用核心版本及校验值。首次安装使用专用数据库和 Redis，生产数据库、Redis 与核心管理端口都应位于私网或回环。
- 准备 [生产环境配置](../panel/.env.example)。`APP_DEBUG=false`，`APP_URL` 使用实际 HTTPS 域名。填写最小范围的 `TRUSTED_PROXY_CIDRS`。默认依赖同源 API，确有跨域需要时仅允许指定的 HTTPS Origin。
- 升级前保存一套可对应同一恢复时点的数据库、Redis、面板 `.env`、存储目录、节点签名密钥、核心配置及流量 WAL。按照 [面板备份与恢复步骤](../panel/docs/vasmax/deployment.md#备份与恢复) 验证归档可读、校验摘要一致和密钥可用。

## 面板

面板镜像构建一次生成 React 和 Blade 所用的静态资源。VPS 安装与更新从校验后的镜像发布哈希文件，新生成的托管 Nginx 配置直接提供这些文件，Laravel 继续提供动态页面与 API。已有手工反代可使用 Octane 静态回退。 [前端架构](../docs/FRONTEND_ARCHITECTURE.md)

面板镜像的构建上下文排除上游文档、截图和本地凭据文件。VPS 使用完整源码快照保留离线文档，容器使用锁文件安装依赖并生成生产静态资源。 [打包范围](../docs/REPOSITORY_SIZE_REPORT.md)

1. 默认使用 [Compose 样例](../panel/compose.vasmax.sample.yaml)。`Dockerfile` 从当前 `panel/` 打包 Laravel 和两套前端静态资源。Web、Horizon 队列和 Laravel 调度使用 UID 1000。宿主机入口为 `127.0.0.1:7001`，Redis 仅接入内部网络，无宿主机端口映射。选择外部私网 MySQL，样例内配置 `REDIS_HOST=redis`。
2. 由部署账号创建权限受限的 `.env`，首次安装给初始化命令临时写权限。初始化仅接受空数据库，管理员密码以隐藏输入设置。正式运行前改为只读挂载，并确保面板进程可以读取。已有数据库使用升级命令，保留原 `APP_KEY` 和生产配置。
3. 使用 [独立进程 Compose 样例](../panel/compose.sample.yaml) 时，Web、队列和调度使用同一镜像及 `VASMAX_RESOURCE_PROFILE`。在 Compose 读取的 `.env` 中选择档位，Shell 环境中的同名变量优先。默认缺省档 `legacy` 保留 Octane 的自动 Worker 数。原节点 WebSocket 仍需显式启用 `websocket` profile 并配置代理。已有外部调度时应禁用重复调度进程。
4. `/admin/` 为管理中心，`/` 为个人中心。`/account` 和原管理路径可继续访问。 [资源档位](../docs/LOW_RESOURCE_VPS.md)
5. [Nginx 样例](nginx/panel.conf.example) 假定 Nginx 是 HTTPS 的唯一入口。反代覆盖转发头，禁用代理缓存，日志仅记录来源、方法、状态和耗时。不要在代理、CDN、APM 或错误追踪中采集订阅路径、查询参数、Authorization 或节点凭证。多层代理需明确哪一层可信，分别检查 IPv4、IPv6、TLS、取源和缓存。

**自定义部署升级前**，确认每套面板有且只有一个调度入口。托管部署由 Supervisor 运行 `php artisan schedule:work`，独立进程样例由 `scheduler` 服务运行。单独启动 Octane 不再附带定时调度，请保留上述进程之一，或由系统每分钟执行一次 `php artisan schedule:run`。缺少调度会导致定时流量重置和审计清理停摆。

版本升级使用 [VPS 运维入口](VPS.md#更新及日常操作)。面板无网页自更新 API，已停止读取 `VASMAX_RELEASE_READ_TOKEN`。若曾单独为此配置令牌，确认无其他用途后从部署环境移除并撤销。

新 Redis 卷使用样例环境的 `VASMAX_REDIS_APPENDONLY=yes`，使用每秒同步的 AOF，突发故障仍可能丢失最近的队列状态。旧部署未设置该变量时沿用原快照模式。迁移已有 Redis 卷时，先备份快照，在原实例在线开启 AOF，确认转换结束且状态正常，再带相同选项重启并核对数据。仅改 Compose 并重启可能丢失旧快照数据。[Redis 持久化说明](https://redis.io/docs/latest/operate/oss_and_stack/management/persistence/)

## 历史资源与插件

旧页面在上游历史中保留来源，当前 Web 入口由 React 和 Blade 提供。 [历史发布包的来源](../docs/UPSTREAMS.md#旧管理端恢复记录)

主题和插件包含可执行代码，由部署账号审查后安装。面板镜像中的内置插件目录保持只读，插件启停和配置使用后台对应功能。挂载自有插件目录时由部署账号先补齐审批过的内置插件，再以只读方式提供。主题公开目录只发布模板 `assets/` 内的静态素材，服务端模板和主题配置文件留在原目录。

## 节点安装与升级

启用 Xray 端点计量前先升级面板和增量表结构，再配对升级节点程序与 Xray。只支持上行标记的节点无法读取或确认带下行标记的事件。旧程序回滚前先排空新格式流水，核对同批数据库和 WAL 恢复点。 [计量边界](../flowcore/README.md) · [部署次序](VPS.md#更新及日常操作)

- [节点安装器](../install.sh) 在新版本校验和版本命令成功后才停止正在运行的 VasmaX 服务。指定 `VASMAX_NODE_RELEASE_TAG` 固定 Release，使用独立可信渠道提供的 `VASMAX_NODE_SHA256` 固定二进制摘要。私有仓库下载由已有访问权的部署账号处理，然后通过 `VASMAX_NODE_ARTIFACT_DIR` 指向本地二进制和对应的 `.sha256` 文件。安装器无需 GitHub Token，且不会自动更改默认流控队列、sysctl、SSH、默认路由或防火墙配置。
- 节点安装、专用核心安装以及 Go 菜单的核心程序维护共享宿主机锁。进入源码部署后，程序升级、核心维护与卸载使用 `install.sh vps`。现有 systemd 单元必须匹配 VasmaX 二进制路径，安装器保留该单元和原停止状态。独立安装失败时尝试恢复备份二进制和原服务状态。没有 systemd 的 Alpine 由部署者管理 OpenRC 生命周期。
- 按 [核心版本锁](../cores/versions.tsv) 选择构建的专用核心及其源码包。停止 VasmaX 管理服务和对应核心后，使用 [核心安装器](../install-flow-core.sh) 携带 Release 标签与独立 SHA256 安装，或者使用 `VASMAX_CORE_ARTIFACT_DIR` 指向离线工件。脚本核对实际 systemd 命令、目标二进制和私有目录，保留旧二进制和已有摘要。二进制与摘要跨目录替换，意外中断后若两者不符，核验组件会拒绝启动严格托管链路。恢复时使用同一批准版本的二进制和摘要，核对后按原顺序启动核心及节点。
- 新面板样例启用 `VASMAX_REQUIRE_FLOW_CORE=true`。已有部署先迁移面板、排空旧计量和退役不受控入站，再启用严格模式。节点设置 `node_heartbeat.flow_control`，使用独立签名凭证和同步 UTC 时钟。每个严格托管节点使用一个核心和相匹配的协议配置。确认实际核心二进制、有签名策略回执以及可用订阅，再逐批迁移。
- 托管 socket、WAL 和二进制摘要归当前服务账户所有并置于私有目录。现有 VasmaX 管理器和核心之间使用仅所有者访问的 socket，当前套件默认给两者保留同一 Unix 用户。纯托管核心可在验证配置后应用 [systemd 限权样例](systemd/core-managed.conf.example) 将能力范围缩小到绑定服务端口。透明代理、网卡模式和旧自定义系统操作不适用该模板。保留系统单元厂商配置，通过本机 drop-in 单独管理限制。

第一次激活时，显式指定的 `--node-config` 会随事务保存私有副本和摘要。续装读取该副本，内容缺失或已安装配置与其不同会停止恢复。旧事务缺少节点导入记录时需人工核对。

## 维护与卸载

核心策略、连接快照、计量恢复和协议限制见 [数据平面说明](../flowcore/README.md)。后台维护下线保存期望状态后等待已加签的节点回执。离线节点需要等重新连接或原租约过期，操作期间继续保留账本。

节点先校验各核心候选配置，应用失败时恢复文件，并尝试把已接触的单元恢复到原运行状态。主机突然掉电时跨文件和服务操作仍可能中断。使用升级前备份确认各配置片段、合并文件和服务状态来自同一版本。旧节点 WebSocket 默认改为回环监听，容器或外部代理需要跨容器访问时应明确指定私网绑定及 TLS 入口。

独立节点使用同机 Nginx 时，重新生成现有配置以应用后端回环绑定、订阅日志和禁止缓存静态订阅文件句柄的设置。通用订阅依赖的远程来源拉取失败时，发布命令报错；通用文件撤下后原地址返回 404。Clash 和 sing-box 本地格式不包含远程来源。订阅目录由 `paths.subscribe` 指定。私有配置根目录下的订阅文件可能无法由 Nginx 工作进程读取，可配置受控的独立目录并把它纳入备份。 [VPS 更新及验收](VPS.md#更新及日常操作)

普通卸载保留配置、日志、WAL、签名密钥和回滚备份。源码部署先核对 systemd 归属和二进制摘要。独立安装找不到可核对的 systemd 服务时保留节点程序。显式 `uninstall --purge` 先要求默认核心停止并检查目录内的挂载点，然后在 `/var/backups/vasmax` 写入权限为 `0600` 的归档和 SHA256。归档失败时保留数据。自定义目录、OpenRC 服务和 sysctl 由部署者维护。卸载归档包含凭证，应在受控存储内加密保管。
