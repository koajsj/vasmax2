# VasmaX2 隔离 VPS 运行验收手册

状态为待授权、未执行。以下操作只用于新建的隔离 VPS，使用合成账号、测试域名和独立的只读 Deploy Key。面板、数据库、节点身份和签名密钥均与生产分开。每次演练记录 UTC 时间、发行版、架构、选定提交、实际工件摘要、操作返回码和脱敏结果。

## 三种部署模式

| 范围 | 系统与启动参数 | 网络 | 服务与数据 |
| --- | --- | --- | --- |
| 仅节点 | 支持的 systemd Linux、amd64 或 arm64、Go 引导工具链。`install.sh vps install --mode node --commit SHA --node-config /root/node.yaml`。 | 可达 GitHub、Go 工具链与模块源、隔离面板 HTTPS。入站只开实际代理协议端口。 | `VasmaX.service` 和启用协议对应的 Xray／sing-box。默认配置、WAL 在 `/etc/vasmax`，应用日志在 `/var/log/vasmax`，另查 systemd 日志。 |
| 仅面板 | 同一 Linux 范围，Docker Engine ≥ 28.3.3、支持 `up --wait-timeout` 的 Compose。`install.sh vps install --mode panel --commit SHA --panel-domain panel.example.com --panel-ipv4 IP --panel-acme-email EMAIL --allow-panel-migrations`。 | 入口 Nginx TCP 443，使用跳转或 ACME 时开放 80。面板端口 7001 绑定 127.0.0.1，MySQL 和 Redis 只在专用网络内。 | `vasmax2-panel` 下的 `panel`、`database`、`redis`。环境在 `/etc/vasmax2/panel`，托管 Nginx 站点在 `/etc/nginx/conf.d/vasmax2-panel.conf`，应用 storage 在 `/var/lib/vasmax2/panel/storage`，数据库和 Redis 使用独立命名卷。 |
| 同机 | 同时满足两组条件。`install.sh vps install --mode all --commit SHA --panel-domain panel.example.com --panel-ipv4 IP --panel-acme-email EMAIL --allow-panel-migrations`。 | 联合上述端口和出口规则，确保代理端口与 HTTPS、SSH 及其他站点互不冲突。 | 首次自动部署在面板就绪后登记本机签名节点。提供现有 `--node-config` 时使用该配置。分别核对面板、节点、核心及回执。 |

三个模式均使用 `/var/lib/vasmax2/releases`、`current`、`logs`、`backups` 和 `restore-points`。初次安装从已审阅的源码入口执行。GitHub 主机公钥通过独立可信渠道核对。SSH Deploy Key 为单仓库只读，也可选择 HTTPS 凭据助手。面板初始管理员可只用用户名，非交互密码用 root 私有文件传入。保留隔离 VPS 的系统快照和与版本配套的恢复件。 [命令、目录及权限](../deploy/VPS.md)

## 安装和升级

| 场景 | 验收证据 |
| --- | --- |
| 全新安装 | 分别在 amd64 和 arm64 实施三种模式，并在 Debian／Ubuntu 与 RHEL 系发行版覆盖预检。记录实际 Linux、Go、Docker、Compose、PHP、MySQL 和 Redis 版本、服务清单及监听地址。TLS/反代与首次签名登记完成后再验收业务。 |
| 私有仓库与依赖失败 | 分别验证有效和无权限的 Deploy Key、未知 SSH Host Key、以及 HTTPS 凭据助手。模拟依赖缺失、下载中断、磁盘不足和 7001 占用，检查返回码、脱敏诊断与无关服务状态。稳定标签优先，记录最终解析的完整 SHA。 |
| 重复与并发 | 同版本重复安装不再初始化。两个安装器、更新与备份及旧核心维护命令相互排斥。中断后锁由内核释放，未完成事务由 `recover` 处理，保存原数据库、配置、密钥和 WAL。 |
| 版本切换 | 分别演练固定 Tag、完整 SHA、显式 `--main`、跨面板版本和跨核心版本。核对候选源码、核心锁、补丁 SHA256、FlowCore 版本、工件和实际安装摘要。确认旧目录保留、活动指针只在检查后提交。 |
| 中断和回退 | 分别在备份前、停写后、迁移开始后、节点启动前后和指针提交前中断。核对日志、事务和备份，检查迁移／新版 WAL 触发兼容性保护。兼容回滚保留新数据，另演练失败时转用隔离数据恢复。 |
| 网络隔离 | 从 VPS 和外部观察点逐项确认 IPv4、IPv6、HTTPS 证书、DNS、代理端口、反代信任网段及 SSH。确认公网无法到达 7001、MySQL、Redis 和核心管理口。对照实际 Docker 网桥与防火墙规则。 |
| 节点独立模式 | 重新生成现存代理和 Nginx 配置。核对同机 Nginx 转发的 WS、gRPC、HTTPUpgrade 后端只监听回环。撤销最后一个账号后检查 SOCKS 入站已经移除。确认 Nginx 工作进程可读取专用订阅目录、无目录索引，并核对订阅 URL 未进入访问或错误日志。 |

## 数据恢复演练

1. 让节点拒绝新的代理流并完成在途上报。在面板切入维护前记录各节点的 `journal_id`、本地 ACK 和面板 `last_sequence`。另外停止可能直接写入数据库的部署脚本、插件任务或其他节点。无法全部停写时，记录哪些账本无法组成一致恢复点。
2. 对全部相关节点和面板取一致窗口的备份。保全当前版本、数据及尚未确认的流水。检查 `SHA256SUMS`、`backup-info`、迁移清单、WAL 水位文件、实际核心摘要、SQL、RDB 和储存目录。导出件异地保存前使用独立密钥加密。分别演练备份不完整、解密和校验失败的处理。
3. 用 `restore BACKUP_ID` 暂存并核对。部署同版本的独立应用，在服务保持停写时把匹配的 SQL 导入专用 MySQL，保留 `APP_KEY`、必要的旧密钥、Redis 和 storage。Redis 原先启用 AOF 时，在隔离容器按既有版本恢复 RDB 并重建 AOF，避免残留 AOF 覆盖恢复点。
4. 核对配套节点配置和凭证。对每个核心检查 WAL 身份与面板账本一致，且本地 `acknowledged ≤ 面板 last_sequence ≤ WAL last_sequence`。面板没有该行只可视作 0，并须确认该 WAL 已获得对应的签名策略。小于本地 ACK 表示备份缺少节点已丢弃的事件。大于 WAL 末端表示节点副本过旧。两种情况均保全两边数据，停止重放并对账。授权租约的未确认预留也需比对。
5. 在隔离环境恢复正确的核心和 WAL 权限，保留本地日志，忽略旧 socket。确认同一节点身份只启动一个实例。先核对面板，再打开节点，核对策略版本、订阅凭证和签名回执。记录重复批次的回执、入账差额和异常记录。隔离环境恢复成功也需单独批准才可切换生产。

## 主链路与计量

- 创建无邮箱管理员和普通账号，确认套餐默认值以及 `null`、`0`、显式值的差别。验证普通访问不能自注册。用管理员分配的初始密码登录，首次改密后旧登录令牌失效，账号 UUID 与订阅令牌保持独立。
- 登记两个设备，在节点未回执、回执过期、撤销及轮换时查看订阅状态。只有具备对应资格的已确认节点可供导入。扫描二维码并在真实客户端连接，轮换后检查旧设备链接失效。
- 在 [协议覆盖矩阵](CAPABILITIES.md) 的受控协议内使用两个账号和同账号两设备，包括共享公网 IP、长连接、UDP 和并发。逐条核对账号／设备／单连接断连、上下行与双向总速率、UTC 日月配额、设备字节、未知域名，以及不同节点的受控回执。
- 在隔离环境验证核心异常退出、磁盘满、网络中断、截断尾行、完整行损坏及面板重复收到流水。比较 WAL、面板明确计量及不确定记录，检查没有重复入账。单核心单次崩溃的 8 MiB 按受控并发写入上限核对，独立记录磁盘持久化、128 MiB WAL 上限与实际 fsync 延迟。
- 若保留旧版节点，分别核对无批次实时处理、旧队列剩余任务和版本化批次。用合成数据检查午夜、配额重置、已存在失败任务及切换前后的账目。启用签名计量前确认旧写入方及旧 HTTP 请求已结束，旧任务队列和失败记录已对账。无批次协议不具备响应中断后的去重保证。
- 若启用无域名独立订阅，区分公网 IP 短时不可用、配置改变与账号撤销：仅经过同账号、同输入验证的已完整发布订阅可退回；首次无完成记录、上游订阅变化或凭据撤销不得回退。可通过 `subscription.server_ip` 显式设置地址。

交付记录标明每项通过、失败或跳过，并附预检、版本、功能回执和恢复前后的量级证据。安装或服务状态通过仅表示对应步骤已执行。
