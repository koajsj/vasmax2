# VasmaX2 部署、升级与恢复

这里的命令和配置用于获得部署授权后的维护窗口。本轮仅核对源码和配置，未构建、启动服务、迁移或部署。

## 部署前

- 从 [VasmaX2 仓库](https://github.com/koajsj/vasmax2) 选择明确的源码修订，记录面板、节点、专用核心版本及校验值。首次安装使用专用数据库和 Redis，生产数据库、Redis 与核心管理端口都应位于私网或回环。
- 准备 [生产环境配置](../panel/.env.example)。`APP_DEBUG=false`，`APP_URL` 使用实际 HTTPS 域名。填写最小范围的 `TRUSTED_PROXY_CIDRS`。默认依赖同源 API，确有跨域需要时仅允许指定的 HTTPS Origin。
- 升级前保存一套可对应同一恢复时点的数据库、Redis、面板 `.env`、存储目录、节点签名密钥、核心配置及流量 WAL。按照 [面板备份与恢复步骤](../panel/docs/vasmax/deployment.md#备份与恢复) 验证归档可读、校验摘要一致和密钥可用。

## 面板

1. 默认使用 [Compose 样例](../panel/compose.vasmax.sample.yaml)。`Dockerfile` 从当前 `panel/` 打包 Laravel 和两套前端静态资源。Web、Horizon 队列和 Laravel 调度使用 UID 1000。宿主机入口为 `127.0.0.1:7001`，Redis 仅接入内部网络，无宿主机端口映射。选择外部私网 MySQL，样例内配置 `REDIS_HOST=redis`。
2. 由部署账号创建权限受限的 `.env`，首次安装给初始化命令临时写权限。初始化仅接受空数据库，管理员密码以隐藏输入设置。正式运行前改为只读挂载，并确保面板进程可以读取。已有数据库使用升级命令，保留原 `APP_KEY` 和生产配置。
3. 使用 [独立进程 Compose 样例](../panel/compose.sample.yaml) 时，确保 Web、队列与调度使用相同镜像。如果需要原节点 WebSocket，显式启用 `websocket` profile 并配置适用于该拓扑的代理。已有外部调度时应禁用重复调度进程。
4. `/{secure_path}/vasmax` 为管理中心，`/account` 为个人中心，`/` 为原用户站。管理中心使用当前源码提供的 React 页面及 Laravel API。需要加载有授权的历史资源时，参照[历史资源接入](#历史资源接入)。
5. [Nginx 样例](nginx/panel.conf.example) 假定 Nginx 是 HTTPS 的唯一入口。反代覆盖转发头，禁用代理缓存，日志仅记录来源、方法、状态和耗时。不要在代理、CDN、APM 或错误追踪中采集订阅路径、查询参数、Authorization、节点凭证或付款密钥。多层代理需明确哪一层可信，分别检查 IPv4、IPv6、TLS、取源和缓存。

## 历史资源接入

有明确使用授权、依赖已修复且已验证兼容的旧管理资源可单独部署。使用 `panel/public/assets/admin/`，容器以只读卷挂载到 `/www/public/assets/admin`。Laravel 提供管理路径和同源 API 的入口，发布包自带的 `index.html` 不需要部署。浏览器所需的模块、样式、语言、worker、字体与图片放入该目录，网页进程对目录只读。

部署 `vasmax-release.json`。字段 `entry` 指向主模块，`styles` 和 `locales` 为有序路径数组，`files` 将每个相对路径映射为小写 SHA256。可选 `extensions` 指定需随页面执行的插件模块。由可信渠道校验清单的独立 SHA256 并填入 `VASMAX_LEGACY_ADMIN_MANIFEST_SHA256`。通过同一修订切换挂载、清单、摘要及 PHP 工作进程。清空摘要时，原管理入口进入 React 管理中心。 [历史发布包的来源与审核](../docs/UPSTREAMS.md#旧管理端恢复记录)

主题和插件包含可执行代码，由部署账号审查后安装。面板镜像中的内置插件目录保持只读，插件启停和配置使用后台对应功能。挂载自有插件目录时由部署账号先补齐审批过的内置插件，再以只读方式提供。主题公开目录只发布模板 `assets/` 内的静态素材，服务端模板和主题配置文件留在原目录。

## 节点安装与升级

- [节点安装器](../install.sh) 在新版本校验和版本命令成功后才停止正在运行的 VasmaX 服务。指定 `VASMAX_NODE_RELEASE_TAG` 固定 Release，使用独立可信渠道提供的 `VASMAX_NODE_SHA256` 固定二进制摘要。私有仓库下载由已有访问权的部署账号处理，然后通过 `VASMAX_NODE_ARTIFACT_DIR` 指向本地二进制和对应的 `.sha256` 文件。安装器无需 GitHub Token，且不会自动更改默认流控队列、sysctl、SSH、默认路由或防火墙配置。
- 节点安装和专用核心安装共享宿主机锁。现有 systemd 单元必须匹配 VasmaX 二进制路径，安装器保留该单元和原停止状态。失败时尝试恢复备份二进制并重启原来运行的服务。记录备份路径，检查服务状态。没有 systemd 的 Alpine 由部署者管理 OpenRC 生命周期。
- 按 [核心版本锁](../cores/versions.tsv) 选择构建的专用核心及其源码包。停止 VasmaX 管理服务和对应核心后，使用 [核心安装器](../install-flow-core.sh) 携带 Release 标签与独立 SHA256 安装，或者使用 `VASMAX_CORE_ARTIFACT_DIR` 指向离线工件。脚本核对实际 systemd 命令、目标二进制和私有目录，保留旧二进制和已有摘要。二进制与摘要跨目录替换，意外中断后若两者不符，核验组件会拒绝启动严格托管链路。恢复时使用同一批准版本的二进制和摘要，核对后按原顺序启动核心及节点。
- 新面板样例启用 `VASMAX_REQUIRE_FLOW_CORE=true`。已有部署先迁移面板、排空旧计量和退役不受控入站，再启用严格模式。节点设置 `node_heartbeat.flow_control`，使用独立签名凭证和同步 UTC 时钟。每个严格托管节点使用一个核心和相匹配的协议配置。确认实际核心二进制、有签名策略回执以及可用订阅，再逐批迁移。
- 托管 socket、WAL 和二进制摘要归当前服务账户所有并置于私有目录。现有 VasmaX 管理器和核心之间使用仅所有者访问的 socket，当前套件默认给两者保留同一 Unix 用户。纯托管核心可在验证配置后应用 [systemd 限权样例](systemd/core-managed.conf.example) 将能力范围缩小到绑定服务端口。透明代理、网卡模式和旧自定义系统操作不适用该模板。保留系统单元厂商配置，通过本机 drop-in 单独管理限制。

## 维护与卸载

核心策略、连接快照、计量恢复和协议限制见 [数据平面说明](../flowcore/README.md)。后台维护下线保存期望状态后等待已加签的节点回执。离线节点需要等重新连接或原租约过期，操作期间继续保留账本。

普通卸载保留配置、日志、WAL、签名密钥和回滚备份。安装器只停止经核对的 systemd 服务，并清理带 VasmaX 管理标记的反代或防火墙条目。显式 `uninstall --purge` 先要求默认核心停止并检查目录内的挂载点，然后在 `/var/backups/vasmax` 写入权限为 `0600` 的归档和 SHA256。归档失败时保留数据。自定义数据目录、单独管理的 OpenRC 服务和 sysctl 由部署者核对处理。卸载归档包含凭证，应在受控存储内加密保管。
