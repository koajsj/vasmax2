# Linux VPS 源码安装与维护

VasmaX2 从指定的 Git 提交准备 VasmaX 节点、两个受控核心和 Laravel 面板。下面的命令由部署者在目标 VPS 的维护窗口执行。

## 初次准备

- 使用带 systemd 的 Debian、Ubuntu、CentOS、RHEL、Fedora、Rocky Linux 或 AlmaLinux。节点支持 amd64 和 arm64。
- 节点需要支持 `GOTOOLCHAIN` 的 Go 引导工具链。面板需要本机 Docker Engine 28.3.3 或更新的受维护正式版，以及支持 `up --wait-timeout` 的 Docker Compose 插件。按发行版官方说明预安装这些组件。`--install-deps` 安装缺失的 Git、curl、OpenSSL 和 CA 包。源码准备会下载锁定的 Go 工具链、依赖和容器镜像。 [Docker Engine 网络修复](https://docs.docker.com/engine/release-notes/28/)
- 私有仓库建议为 VPS 配置单仓库、只读的 GitHub Deploy Key。把私钥留在 root 的 SSH 目录或用已有 SSH Agent，为 GitHub 主机密钥使用独立可信渠道校验。HTTPS 用 `--github-https` 和已有 Git 凭据助手。不要把 Token 写进 URL 或命令。 [GitHub Deploy Key](https://docs.github.com/en/authentication/connecting-to-github-with-ssh/managing-deploy-keys)
- 从只读仓库取一份审阅过的启动脚本所在源码。首次执行可在该目录使用以下命令。部署版本目录属于 root，取源码的 SSH 或 Git 凭据留在宿主机。

```sh
sudo bash ./install.sh vps preflight --mode all
```

预检报告硬件、文件系统、相关程序、服务、目录和监听端口。源码准备默认待检查空间为节点 8 GiB、面板 6 GiB、同机 12 GiB，另外检查 Docker 数据目录所在文件系统。备份和大型账本可能需要更多空间。

## 安装和 HTTPS

```sh
# 单独安装节点。管理节点用 root 私有的现有配置文件。
sudo bash ./install.sh vps install --mode node --node-config /root/vasmax-node.yaml

# 面板与节点同机。首次输入管理员用户名和高强度密码。
sudo bash ./install.sh vps install --mode all --panel-domain panel.example.com --allow-panel-migrations

# 面板单独部署时使用 --mode panel。
# 无终端安装时追加 --admin-account 与 --admin-password-file。
```

省略 `--node-config` 时，新节点使用独立模式配置，初始协议列表为空。首次同机安装完成后，从面板登记逻辑节点、配置协议，使用原 `vasmax` 菜单导入根用户持有的节点签名配置。启用了严格设备模式的节点需要有效 HTTPS、签名配置回执和活动租约，设备订阅中心才会显示可用节点。已有节点保留 `/etc/vasmax/config.yaml`。`--admin-password-file` 应由 root 所有且仅 root 可读，内容为单行密码。首个管理员和普通账号都可以只用用户名，也保留已有邮箱账号的登录方式。

首次安装创建 `/etc/vasmax2/panel/nginx.conf.example`。按主机现有运维方式安装可信证书，替换其中的证书路径，检查同域名站点、IPv4／IPv6 和 80／443 端口，审阅并安装到 Nginx 使用的目录。经 `nginx -t` 确认后由部署者重载 Nginx。Compose 只发布 `127.0.0.1:7001`，数据库和 Redis 没有宿主机端口。面板首次只信任两个专用网桥的宿主机 IPv4 网关。网桥重建或更换反代时，核对 `TRUSTED_PROXY_CIDRS`，只允许实际入口地址。公开 HTTPS 校验只请求 `/account` 并要求 HTTP 200。管理员入口由 `admin-url` 在当前终端显示。WebSocket 默认关闭，既有部署自行按需配置和限流。

```sh
sudo bash /var/lib/vasmax2/current/install.sh vps verify-https
sudo bash /var/lib/vasmax2/current/install.sh vps verify-https --ipv6
sudo bash /var/lib/vasmax2/current/install.sh vps admin-url
```

面板使用本地 Docker，从该版本的 `panel/` 构建 Web、队列和调度镜像。自装插件 PHP 源码和授权的旧管理资源需要单独配置挂载、备份与版本核对。Docker 和系统镜像由部署者审核可信来源及摘要。

GitHub 的手动审阅工作流按架构使用原生 Linux runner。VPS 仍使用本机架构构建，审阅工作流的结果不切换已安装版本。

## 更新及日常操作

```sh
sudo bash /var/lib/vasmax2/current/install.sh vps status
sudo bash /var/lib/vasmax2/current/install.sh vps logs
sudo bash /var/lib/vasmax2/current/install.sh vps backup
sudo bash /var/lib/vasmax2/current/install.sh vps update --tag v1.2.3 --allow-panel-migrations
```

版本默认选择最近的稳定 `vX.Y.Z`，可用 `--tag`、`--commit`（完整 SHA）或显式 `--main`。上例的版本号是格式示例。已有独立面板继续使用自身的 Compose 和数据库维护流程。升级单独既有节点到源码管理时，从审阅过的 checkout 运行 `install.sh vps update --mode node`。安装器拒绝接管路径和实际启动命令不符的服务。普通 `vasmax` 菜单和旧安装命令仍可用于原有运维，源码管理的程序及核心统一通过 `install.sh vps update` 升级，避免版本指针与已安装程序不一致。

更新、备份、卸载和独立核心维护共用 `/run/vasmax-installer/lock` 的非阻塞内核锁。锁冲突立即退出，进程退出后由内核释放。中断留下的部署事务须经 `recover` 处理。源码部署启用后，旧入口拒绝替换受管理的节点或核心。`status` 会核对节点当前安装的三件二进制和两个核心的摘要。构建失败时在 root 私有运维目录保留有大小上限的构建诊断。Git 失败时检查预先配置的只读凭据和主机密钥。

升级前从隔离目录准备源码、核心补丁和工件。面板更新先停止 Web、队列和调度写入，节点停止经核对的自有服务，随后对数据做备份。所有面板版本升级要求 `--allow-panel-migrations`。发现新增、修改或移除的 Laravel 迁移时，另需 `--allow-changed-migrations`。先审阅每个变更的升级动作、批量数据修改和兼容方向，再显式开启。检查通过后才切换 `/var/lib/vasmax2/current`。节点健康检查确认 systemd 服务状态，节点是否完成策略下发及代理端到端工作需在面板核对。面板还检查本机账户页面和 Supervisor 子进程。

`start`、`stop` 和 `restart` 按部署范围操作。卸载后保留配置、账本、卷、已停机的 MySQL／Redis 容器、历史镜像及版本目录。要重新启用，保留审阅过的入口版本并执行 `install`。普通 Laravel 更新复用数据库和 Redis 的既有容器，数据库引擎升级单独安排。运维步骤日志在 `/var/lib/vasmax2/logs/`，备份和错误上下文仅限 root。诊断日志以及备份包含部署信息，仅在受控环境中访问。

从旧节点升级后，现有 Nginx 配置不会自动迁移。生成器输出包含 `# VasmaX config version: 2`，监听 80/443 的 IPv4 和 IPv6，并将订阅日志关闭。先备份并审阅所有同域名配置及手工修改、端口冲突和回环后端；通过协议安装菜单重新生成时，每个已存在的域名文件都要求明确确认覆盖。生成会替换整个文件，须人工合并自定义内容；取消则保留原文件。部署者检查配置后再自行执行 `nginx -t` 和重载，切勿假定安装新版二进制已改变存量配置。

独立订阅的默认 `paths.subscribe: /etc/vasmax/subscribe/` 位于 root 的 `0700` 私有目录中，Nginx worker 通常无法穿越，因此必须单独配置。先从实际生效的 Nginx 主配置 `user` 指令和 systemd/容器运行信息确认 worker 的 UID、主组和附加组；不要假定总是 `nginx` 或 `www-data`。在宿主机创建专用组，仅把实际 worker 加入该组，并重新启动 worker 使组成员关系生效。可使用 root 拥有、专用组所属且模式为 `2750` 的独立目录（例如 `/var/lib/vasmax-subscriptions/subscribe`），确保每一级父目录仅授予必要的遍历权限；在节点配置中将 `paths.subscribe` 指向该目录。订阅子目录继承 setgid 组，生成文件为 `0640`。不要把 `/etc/vasmax`、密钥、WAL、配置、数据库凭据或备份授予该组。新目录须预先存在，路径各级不得为符号链接；Nginx 模板也禁止订阅路径中的符号链接。若使用 ACL，须配置父目录遍历和默认 ACL，并检查生成文件的有效 ACL 掩码；不要扩大其他用户权限。

远程订阅 URL 保存到 `/etc/vasmax/subscribe_remote/remoteSubscribeUrl`，仅在固定位置不存在时尝试读取配置订阅路径对应的旧私有文件。切换订阅目录前，由 root 将旧文件迁入固定位置并保留私有权限。订阅盐保留在 `/etc/vasmax/subscribe_local/`。生成器拒绝经过符号链接、属主有误或对其他用户开放写权限的订阅目录。重新生成后检查目录与文件的属主、组、模式、ACL 和每级路径的执行权限，再按站点策略清理旧文件。订阅内容包含凭据，专用组成员和备份访问均需受限。

现有面板 Compose 不挂载独立节点订阅目录。如果自行将目录只读挂载到容器化 Nginx，须核对容器 worker UID/GID 与宿主机映射、user namespace 和附加组，避免把整个 `/etc/vasmax` 挂入容器。SELinux 环境需为该独立目录配置允许 Nginx 读取的持久标签；AppArmor 环境需允许相应路径读取及父目录遍历。不要关闭强制访问控制或对私有状态递归重标记。实际权限、标签和 worker 访问结果必须由部署者在目标环境验证。二进制启动成功后若升级中断，先保全现场和 WAL，再判断旧程序能否读取当前状态。 [独立节点源码检查](../docs/FULL_PROJECT_REVIEW.md#本次未闭环项)

## 备份、恢复和回滚

每次升级的快照与手动备份在 `/var/lib/vasmax2/backups/`。面板数据含 MySQL 事务导出、Redis RDB、应用 storage 和环境文件。节点备份默认配置、核心配置、控制 WAL、密钥和日志，以及原程序、systemd 文件和核心 SHA256 标记。外置存储需按实际部署单独备份。备份遇到指定数据目录内的独立子挂载或面板配置指向外置 MySQL／Redis 时会停止。自定义节点路径、外部证书、插件挂载和外部节点需纳入同一维护窗口。

`backup-info` 记录 UTC 时间、项目提交、部署范围、MySQL 版本和已安装核心摘要。`panel-migrations.tsv` 保存已运行迁移，`panel-flow-watermarks.tsv` 和 `panel-legacy-traffic-watermarks.tsv` 分别保存可用的 FlowCore 与兼容节点确认进度。`wal-*.json` 保存节点 WAL 的 ID、确认与末尾序号、策略版本、未结算意向和尾行状态。默认节点缓存包含在 `node-data.tar.gz` 中，自定义 `paths.cache` 需单独封存。`core-*.provenance.txt` 仅在已安装摘要与历史版本工件一致时随备份保留。只备份节点或只备份面板时，需要单独协调配对快照。备份在 root 私有目录以原格式保存，使用加密卷或独立密钥保护归档及异地副本。SQL 事务一致性要求相关表使用 InnoDB，并在全部写入方停写期间封存。 [MySQL 备份一致性](https://dev.mysql.com/doc/refman/8.4/en/backup-policy.html)

使用兼容模式的节点须先升级面板并应用收据表迁移，再升级节点。此入口沿用原有兼容模式开关，要求 FlowCore 的面板仅接受受控核心流量。升级前停止旧上报方，核对并处理旧流量作业。遇到旧 `traffic.json` 时保留原文件，按旧面板账单对账。恢复时将 `legacy-traffic/traffic-ledger.json` 与面板收据表配对，比较节点末尾批次和面板确认水位。面板可能已收到仍保存在待发队列头部的批次，这是可重放的正常情况。若恢复点缺失已在节点清除的批次，保持停写并对账。

```sh
sudo bash /var/lib/vasmax2/current/install.sh vps restore "$BACKUP_ID"
sudo bash /var/lib/vasmax2/current/install.sh vps rollback "$TARGET_COMMIT" --confirm-recovery-compatibility
sudo bash /var/lib/vasmax2/current/install.sh vps recover
```

执行前设置 `BACKUP_ID` 或 `TARGET_COMMIT`。`restore` 校验封存摘要和归档目录，再复制到 `/var/lib/vasmax2/restore-points/`。更新事务未完成时仍可用已审阅的入口暂存恢复件，不导入活动数据库。数据恢复先在隔离环境验证，将同个恢复点的 SQL 导入专用 MySQL、按照 Redis 运行版本和 AOF 策略正确导入 RDB，再验证配对的环境密钥、面板数据和节点 WAL。禁止把旧 WAL 直接合并到新账本。 [面板数据恢复流程](../panel/docs/vasmax/deployment.md#备份与恢复)

当旧版本与最新数据兼容时，`rollback` 切到本机已有且符合当前来源校验的历史工件和面板镜像。早期缺少制品来源文件的节点版本需要先在隔离环境重新核对工件。自动恢复在已开始迁移或新节点可能写入 WAL 后保留事务并停止写入。应先核对数据库迁移状态、签名协议以及 WAL 格式。确认旧程序可以安全读写当前数据后使用 `recover --confirm-recovery-compatibility`。首次初始化已写入数据库时用 `recover --resume-initialization` 和原管理员凭据继续事务。首次安装中断时若版本指针尚未建立，从原安装使用的已审阅 checkout 执行 `recover`。若卸载中断，使用 `status` 查看状态并重试 `uninstall`。 [恢复演练与核对顺序](../docs/VPS_ACCEPTANCE.md#数据恢复演练)

## 常见失败

- **私有仓库访问失败**：检查 Deploy Key 所属仓库、SSH Agent、已校验的主机公钥。已部署的源码不会被直接覆盖。
- **端口或服务冲突**：先确认资源归属。面板端口 7001 或同名 Compose、卷、网桥属于其他项目时会停止。节点仅接管可验证归属的标准路径。
- **面板启动后无法登录**：使用域名和有效 HTTPS。检查实际转发来源是否在精确的网桥信任列表内，Nginx 是否覆盖而非附加外部转发头。
- **订阅暂无可用节点**：检查签名回执、租约、账号和设备状态、核心类型、授权节点与 HTTPS。systemd 已启动只表示本机进程状态。
