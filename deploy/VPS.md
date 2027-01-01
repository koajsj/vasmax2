# Linux VPS 源码安装与维护

VasmaX2 从指定的 Git 提交准备 VasmaX 节点、两个受控核心和 Laravel 面板。下面的命令由部署者在目标 VPS 的维护窗口执行。

## 初次准备

- 使用带 systemd 的 Debian、Ubuntu、CentOS、RHEL、Fedora、Rocky Linux 或 AlmaLinux。节点支持 amd64 和 arm64。
- 准备新节点工件需要 Go 1.21 或更新的正式版引导工具链。面板需要本机 Docker Engine 28.3.3 或更新的受维护正式版，以及支持 `up --wait-timeout` 的 Docker Compose 插件。`--install-deps` 可从系统软件源安装缺失的 Go、Git、curl、OpenSSL、CA 包及所选网站工具。交互式向导在安装前询问。交互式向导遇到低于最低版本的系统 Go 时会停止。一键入口在本机缺少合格 Go 且需要准备新节点工件时，使用与 `go.mod` 对应的官方归档，并通过 `deploy/go-bootstrap.sha256` 中的架构摘要校验后解包到本次安装的私有暂存目录。Docker 与 Compose 由部署者维护。源码准备下载精确锁定、经 Go 校验和数据库验证的工具链以及项目依赖。 [Go 工具链](https://go.dev/doc/toolchain) · [Docker Engine 网络修复](https://docs.docker.com/engine/release-notes/28/)
- 首次向导通过 HTTPS 匿名获取公开仓库源码，旧版安装保存的令牌不影响这个入口。显式指定 --github-https 且无托管令牌时也使用匿名拉取，忽略系统和用户 Git 配置。公开仓库能读取 main 不证明令牌有效或权限范围正确。显式 `install`、`update` 和 `versions` 仍支持使用 root 私有的 `/etc/vasmax2/github-read-token`。私有仓库可先用 `github-auth` 录入单仓库只读令牌，再使用显式安装命令。也可用已有 SSH Deploy Key，访问前从独立可信来源核对主机公钥。令牌停用后，可用 `sudo bash ./install.sh vps github-auth-remove` 移除服务器副本，并在 GitHub 撤销。
- 从只读仓库取一份审阅过的启动脚本所在源码。首次执行可在该目录使用以下命令。部署版本目录属于 root，取源码的 SSH 或 Git 凭据留在宿主机。

```sh
sudo bash ./install.sh vps preflight --mode all
```

首次配置面板时 Low 和 Custom 要求总内存至少 1792 MiB、可用至少 1408 MiB，Standard 要求至少 2 核、总内存 2816 MiB、可用 2304 MiB。源码构建还需要额外余量。预检报告硬件、文件系统、相关程序、服务、目录和监听端口。源码准备默认待检查空间为节点 8 GiB、面板 6 GiB、同机 12 GiB，另外检查 Docker 数据目录所在文件系统。备份和大型账本可能需要更多空间。

首次托管网站向导识别到独立运行的 UFW 时，可在确认后通过专用应用档案开放 80/tcp、443/tcp 和自动登记节点所需的 VPN 端口。也可用 `--manage-ufw` 进入交互确认。主机其他规则及云安全组由现有管理方维护。用 `install.sh vps firewall-status` 查看项目规则，`firewall-remove` 经确认后移除。卸载保留该规则，可按需显式移除。若自动添加中断，恢复流程使用同一档案。firewalld、nftables 和无法确认规则所有权的主机由管理员处理。原节点菜单在 UFW 或 firewalld 生效时保留既有规则。使用 iptables 时仅管理带 `vasmax-managed` 标记的规则，发现同等的未标记规则会止步并提示人工处理。

## 安装和 HTTPS

全新 VPS 可按 [README 的一键安装命令](../README.md#一键安装)运行 `sudo bash ./install.sh vps quick vpn.example.com --confirm-install`。此入口选择同机部署、托管 HTTPS 和 Hysteria2 UDP 8443，使用当前检出的完整提交，通过私有终端交付临时管理员凭据。`--confirm-install` 确认补装依赖、初始化托管数据库、签发 HTTPS 证书和启动服务。受支持的全新 Debian 或 Ubuntu 主机缺少 Docker 时，也会添加官方签名源，Docker 和 containerd 软件包可能启动服务。请提前放行 TCP 80/443 和 UDP 8443；此入口不会添加 UFW 入站规则。一键安装在安装 Docker 和网站组件前准备 Go 引导工具链。临时工具链随正常暂存清理移除，重跑时有已校验的节点工件即可跳过此步骤。用 apt 补装依赖时保留已修改的配置文件，跳过 needrestart 的交互与自动重启。

需要手工指定 NAT 公网地址、仅安装节点、仅安装面板或选配非默认协议时，改用 `sudo bash ./install.sh vps`。从已检出的目录启动时，使用当前完整提交号。从源码压缩包启动时，按提示输入对应提交号。已有部署通过 `update` 显式选择目标并保留配置。

可在首次配置前，从仓库目录运行交互命令 `sudo bash ./install.sh vps prepare`。选择部署模式后，安装器准备对应的程序或镜像，按提交保存在本机，并保留原有依赖安装确认。该阶段不创建数据库或管理员，也不启动面板、节点和网站。记下提交号。随后在同一源码目录、同一提交运行 `sudo bash ./install.sh vps` 并选择相同模式。向导优先核验本机对应的源码和工件缓存，无需重新从 GitHub 拉取该提交。若同机准备或一键安装在构建面板镜像时中断，重跑原命令可重用已核验的节点工件。缺少的依赖、镜像及 HTTPS 证书仍按正常流程取得。进入激活阶段后如果出现未完成事务，按本页续装流程处理。

首次面板向导可选择在网站设置正式密码。一键安装默认要求网页改密，在发布首装事务前就保存这个选择。终端仅向交互会话显示随机临时密码，数据库存储其哈希。用临时凭据打开 HTTPS 管理域名下的 `/account?login=admin`，按已启用的管理员验证方式登录并修改密码，再用新密码进入后台。

续装时，如果管理员已创建，请输入可登录的完整权限管理员账号和当前密码。受限、已封禁、停用或关闭的账号无法续装。如果还没创建，请按终端提示设置账号和密码，安装器会保留已记录的首次网页改密要求。旧版中断事务可能没有这项记录，请直接设置强密码，登录后在账户安全页确认。

```sh
# 固定为当前已审阅的源码提交，在仓库目录内执行。
SOURCE_COMMIT="$(git rev-parse --verify 'HEAD^{commit}')"

# 单独安装节点。管理节点用 root 私有的现有配置文件。
sudo bash ./install.sh vps install --github-https --commit "${SOURCE_COMMIT:?请先核对源码提交}" \
  --mode node --node-config /root/vasmax-node.yaml

# 面板与节点同机。首次输入管理员用户名和高强度密码。
sudo bash ./install.sh vps install --github-https --commit "${SOURCE_COMMIT:?请先核对源码提交}" \
  --mode all --panel-domain panel.example.com --allow-panel-migrations

# 面板单独部署时使用 --mode panel。
# 无终端安装时追加 --admin-account 与 --admin-password-file。
```

新的同机安装使用托管 Nginx、无既有节点配置时，HTTPS 启用后自动登记本机签名节点，生成「个人 VPN」访问策略并写入 root 私有配置。默认 Hysteria2 8443/udp，可通过 `--vpn-protocol anytls --vpn-port 8443` 使用 AnyTLS TCP，可选 `--node-name`。纯节点模式可通过 `--node-config` 提供已有配置，否则启用空协议的独立模式。同机模式可使用 `--no-init-node` 跳过登记，外部反代和已有节点需沿现有配置接入。启用了严格设备模式的节点需要有效 HTTPS、签名配置回执和活动租约，设备订阅中心才会显示可用节点。已有节点保留 `/etc/vasmax/config.yaml`。`--admin-password-file` 应由 root 所有且仅 root 可读，内容为单行密码。首个管理员和普通账号都可以只用用户名，也保留已有邮箱账号的登录方式。

默认面板安装从 A、AAAA 和本机地址推断公网 IP，然后由宿主机 Nginx 接入 HTTP-01、HTTPS 和续期。NAT 环境显式提供公网地址，证书联系人是可选项。用户中心为 `https://面板域名/`，管理后台为 `https://面板域名/admin/`。仅节点模式不使用网站组件。同机节点需预留网站 TCP 80 和 443。Compose 仅发布回环端口，数据库和 Redis 没有宿主机端口。 [双栈、子域名、自备证书与外部反代](../docs/WEB_ACCESS_SETUP.md)

```sh
sudo bash /var/lib/vasmax2/current/install.sh vps verify-https
sudo bash /var/lib/vasmax2/current/install.sh vps verify-https --ipv6
sudo bash /var/lib/vasmax2/current/install.sh vps admin-url
sudo bash /var/lib/vasmax2/current/install.sh vps setup-code
```

新装同机自动登记后，完整权限管理员登录，在「首次设置」输入终端代码。向导等待节点确认，复用普通建号表单和个人中心的设备订阅。已完成或未启用同机自动登记的部署无法重新开启向导。

面板使用本地 Docker，从该版本的 `panel/` 构建 Web、队列和调度镜像。Blade 在 PHP 容器内渲染页面。安装或更新时从对应面板镜像发布哈希资产，新生成的托管 Nginx 配置从 `/var/lib/vasmax2-web/static/build/assets` 读取，旧资产保留以支持历史页面和回滚。已有 Nginx 自定义站点仍可由 Octane 返回静态资源，是否启用直供由运维者按当前模板审阅。 [前端架构](../docs/FRONTEND_ARCHITECTURE.md)

自装插件 PHP 源码和授权的旧管理资源需要单独配置挂载、备份与版本核对。托管构建的基础镜像及首次部署的数据库与 Redis 镜像使用固定索引摘要。已有数据库和 Redis 容器的镜像升级仍需专门维护。 [镜像来源](../docs/UPSTREAMS.md)

手动面板工作流按架构输出归档和 SHA256。维护者从可信来源核对归档摘要并导入本机 Docker 后，可把完整镜像 ID 传给 `--panel-image-id`。安装器核对 SHA-256、Linux 架构和候选提交标签。未提供预导入镜像时可在 VPS 构建。首次安装可用 `--resource-profile low` 下调面板常驻开销。 [低配 VPS 配置](../docs/LOW_RESOURCE_VPS.md)

### Docker 可选安装与访问验收

建议复用能通过预检的 Docker Engine 28.3.3 或更新正式版和 Compose。全新面板或同机向导会检查 Docker 是否已安装，显式 `install` 命令可额外传入 `--install-docker`。自动安装适用 Debian 12/13、Ubuntu 22.04/24.04/26.04 LTS 的 amd64 和 arm64。所有入口都会核对发行版、已有服务和数据目录，再使用 Docker 的签名 apt 软件源及架构匹配的候选包。一键入口用 `--confirm-install` 确认，交互向导单独询问 `INSTALL DOCKER`。软件包可能启用并启动 Docker 和 containerd，Docker 会管理自身网络规则。检测到旧软件包、数据目录或其他 Docker 软件源时会停下。仅节点安装无需 Docker。 [Debian 软件源](https://docs.docker.com/engine/install/debian/) · [Ubuntu 软件源](https://docs.docker.com/engine/install/ubuntu/)

安装日志中的回环 HTTPS 检查仅验证本机反代和证书。随后从另一网络打开公网域名和 `/admin/`，验证外部 DNS、路径及证书。再用普通账号登记设备，在目标客户端导入该设备订阅，最后建立连接并核对实际转发和计量。HTTPS、导入和转发分别记录结果。

## 更新及日常操作

`current/install.sh` 跟随正在选用的版本，适合首装后领取设置代码和核对网站。更新、回滚与事务恢复请一直使用固定新版入口。先把 `OPS_COMMIT` 设为本机已安装、已审阅的新版完整 40 位提交号，把 `TARGET_COMMIT` 设为目标提交号。确认下列版本目录中的 `install.sh` 和相邻的 `deploy/vps.sh` 都存在，缺少后者时入口可能回退到 `current`。也可以把 `VPS_INSTALLER` 设为另一份完整、已审阅的固定新版源码中的绝对路径。按需单独选择命令。

```sh
VPS_INSTALLER="/var/lib/vasmax2/releases/${OPS_COMMIT:?请先指定运维版本}/install.sh"

sudo bash "$VPS_INSTALLER" vps status
sudo bash "$VPS_INSTALLER" vps logs
sudo bash "$VPS_INSTALLER" vps versions --github-https
sudo bash "$VPS_INSTALLER" vps backup
sudo bash "$VPS_INSTALLER" vps backup-list
sudo bash "$VPS_INSTALLER" vps update --github-https --commit "${TARGET_COMMIT:?请先指定目标版本}" --allow-panel-migrations
```

版本默认选择最近的稳定 `vX.Y.Z`，可用 `--tag`、`--commit`（完整 SHA）或显式 `--main`。已有独立面板继续使用自身的 Compose 和数据库维护流程。升级单独既有节点到源码管理时，从审阅过的 checkout 运行 `install.sh vps update --mode node`。安装器拒绝接管路径和实际启动命令不符的服务。普通 `vasmax` 菜单和旧安装命令仍可用于原有运维，源码管理的程序及核心统一通过 `install.sh vps update` 升级，避免版本指针与已安装程序不一致。

更新、备份、卸载和独立核心维护共用 `/run/vasmax-installer/lock`。中断留下的事务须经 `recover` 处理。源码部署启用后，旧入口拒绝替换受管理的节点或核心。`status` 会核对节点工件摘要，维护面板只读运维摘要。构建失败时在 root 私有目录保留有大小上限的诊断。Git 失败时检查只读凭据有效期、授权仓库和主机公钥。

升级前从隔离目录准备源码、核心补丁和工件。面板更新先停止 Web、队列和调度写入，节点停止经核对的自有服务，随后对数据做备份。所有面板版本升级要求 `--allow-panel-migrations`。发现新增、修改或移除的 Laravel 迁移时，另需 `--allow-changed-migrations`。先审阅每个变更的升级动作、批量数据修改和兼容方向，再显式开启。检查通过后才切换 `/var/lib/vasmax2/current`。节点健康检查确认 systemd 服务状态，节点是否完成策略下发及代理端到端工作需在面板核对。面板还检查本机账户页面和 Supervisor 子进程。

本轮更改两份历史迁移 `2025_01_05_131425` 和 `2025_07_27_000001` 的安全检查。已执行的迁移不会自动重跑。老库如有非空 ips、excludes 或非默认 Hysteria ALPN，先离线备份并核对新版策略映射，不要清空字段来通过检查。回退时旧表无法表示的协议、编号及非空模板会阻止对应反向迁移。请使用配对备份恢复，勿对生产库执行逐步降级。

已移除自助注册。历史邀请码表保留，不删除已有用户。本版安装器预检会拒绝含旧注册或邀请码控制器的目标。不要使用旧安装器回滚到开放注册的面板，否则旧的签发入口和未过期邀请码可能重新可用。跨版本升级时，审阅历史迁移 `2026_12_07_000001_create_vasmax_account_invitations.php` 和目标提交中的其他迁移后，可用 `update --github-https --commit "$TARGET_COMMIT" --allow-panel-migrations --allow-changed-migrations`。低配 VPS 可选用预导入的同提交面板镜像。

`start`、`stop` 和 `restart` 按部署范围操作。源码卸载先核对服务归属及各现存二进制与活动版本的摘要。校验失败时保留程序并报告路径。卸载后保留配置、账本、卷、已停机的 MySQL／Redis 容器、历史镜像及版本目录。要重新启用，保留审阅过的入口版本并执行 `install`。普通 Laravel 更新复用数据库和 Redis 的既有容器，数据库引擎升级单独安排。运维步骤日志在 `/var/lib/vasmax2/logs/`，备份和错误上下文仅限 root。托管 Nginx 访问日志采用固定字段，含请求 ID、状态码和耗时。确认发行版的 Nginx logrotate 覆盖 `vasmax-panel-access.log` 并按实际运维要求限制读权限、大小和留存。保留站点错误日志的脱敏边界，排查时通过请求 ID 与服务健康对照。

面板和签名节点分开升级时，先升级面板。新版节点要求签名快照包含基础配置和面板统一节点 ID。核对 `node_id` 对应所登记的签名凭据，升级后在后台查看对应节点的应用回执。 [面板升级次序](../panel/docs/vasmax/deployment.md#初始化与升级次序)

启用 Xray 新口径前先升级面板与设备、域名的增量表结构，再成对升级 VasmaX 节点程序和 Xray。只有声明相应能力的节点可以读取和确认带端点标记的 WAL。旧面板拒收时，节点保留待上报记录。程序回滚前先确认这些事件已入账且 WAL 已排空，再核对对应备份。旧签名账号回执缺少凭证摘要时，账号订阅等待下一次快照确认。设备回执继续依赖自身凭证版本。 [计量和兼容矩阵](../docs/FULL_PROJECT_REVIEW.md#xray-端点计量)

托管面板的哈希资源按每次发布修订记录。升级复用同名资源前，安装器检查该文件由 root 持有、组和其他用户不可写、内容与候选镜像一致。先在 VPS 运行 `install.sh vps assets-status` 查看占用和计划。确需清理时，使用 `install.sh vps assets-prune --confirm-asset-prune`。首次确认开始新观察到的退役版本的 30 天等待期，已满期的其他文件仍可被回收。活动、可回滚、在途更新和清单不完整的版本优先保护，未登记的旧文件不会自动删除。旧的可回滚版本缺少清单时，清理入口只报告占用。不要通过手填清单或删除版本目录强行解锁。

GeoData 手工更新与 cron 共用安装锁。一次 Loyalsoldier Release 查询固定两份资产的 Release ID、资产 ID 和 SHA-256。两份文件全部通过校验后发布同一代次，并保存 `upstream-release.json`。上游未标记为不可变时，标签仍由发布者控制，下载内容必须匹配本次查询取得的两个摘要。发布中断时核对 `current.env`、`previous.env`、`applied.env` 和 Xray 状态。已确认的上一代保留在 `/usr/local/xray-core/geodata`。后续更新会持锁清理本项目留下的私有下载暂存目录，不清理已发布代次。此入口由 systemd 管理的 Xray 消费。sing-box 使用独立规则集，旧 GeoData 文件不再复制；独立 OpenRC 部署由维护者管理规则与核心生命周期。 [Release 资产摘要](https://docs.github.com/en/rest/releases/assets)

主机没有 `/etc/cron.d` 时，安装会提示跳过 GeoData 定时任务。仍可在 `vasmax` 的核心管理中手动更新 GeoData。主机已有 cron 目录时，安装继续核对目录与任务文件的归属和权限。

传统核心菜单从上游 GitHub Release 选择与架构匹配的归档，以官方 HTTPS 元数据的 SHA256 校验下载内容。元数据缺失、限流或摘要不匹配时停止替换。受控版本继续使用固定提交与补丁的工件流程。 [Release 元数据](https://docs.github.com/en/rest/releases/releases#get-the-latest-release)

从旧节点升级后，现有 Nginx 配置不会自动迁移。生成器输出包含 `# VasmaX config version: 2`，监听 80/443 的 IPv4 和 IPv6，并将订阅日志关闭。先备份并审阅所有同域名配置及手工修改、端口冲突和回环后端；通过协议安装菜单重新生成时，每个已存在的域名文件都要求明确确认覆盖。生成会替换整个文件，须人工合并自定义内容；取消则保留原文件。部署者检查配置后再自行执行 `nginx -t` 和重载，切勿假定安装新版二进制已改变存量配置。

独立订阅的默认 `paths.subscribe: /etc/vasmax/subscribe/` 位于 root 的 `0700` 私有目录中，Nginx worker 通常无法穿越，因此必须单独配置。先从实际生效的 Nginx 主配置 `user` 指令和 systemd/容器运行信息确认 worker 的 UID、主组和附加组；不要假定总是 `nginx` 或 `www-data`。在宿主机创建专用组，仅把实际 worker 加入该组，并重新启动 worker 使组成员关系生效。可使用 root 拥有、专用组所属且模式为 `2750` 的独立目录（例如 `/var/lib/vasmax-subscriptions/subscribe`），确保每一级父目录仅授予必要的遍历权限；在节点配置中将 `paths.subscribe` 指向该目录。订阅子目录继承 setgid 组，生成文件为 `0640`。不要把 `/etc/vasmax`、密钥、WAL、配置、数据库凭据或备份授予该组。新目录须预先存在，路径各级不得为符号链接；Nginx 模板也禁止订阅路径中的符号链接。若使用 ACL，须配置父目录遍历和默认 ACL，并检查生成文件的有效 ACL 掩码；不要扩大其他用户权限。

远程订阅 URL 保存到 `/etc/vasmax/subscribe_remote/remoteSubscribeUrl`，仅在固定位置不存在时尝试读取配置订阅路径对应的旧私有文件。切换订阅目录前，由 root 将旧文件迁入固定位置并保留私有权限。通用订阅合并远程来源，Clash 和 sing-box 只含本机配置。远程源拉取失败时停止提供本轮通用订阅并报告失败。变更来源先撤下已生成的通用文件，再重新生成。客户端已导入的副本需要自行刷新。订阅盐保留在 `/etc/vasmax/subscribe_local/`。生成器拒绝经过符号链接、属主有误或对其他用户开放写权限的订阅目录。重新生成后检查目录与文件的属主、组、模式、ACL 和每级路径的执行权限，再按站点策略清理旧文件。订阅内容包含凭据，专用组成员和备份访问均需受限。

现有面板 Compose 不挂载独立节点订阅目录。如果自行将目录只读挂载到容器化 Nginx，须核对容器 worker UID/GID 与宿主机映射、user namespace 和附加组，避免把整个 `/etc/vasmax` 挂入容器。SELinux 环境需为该独立目录配置允许 Nginx 读取的持久标签；AppArmor 环境需允许相应路径读取及父目录遍历。不要关闭强制访问控制或对私有状态递归重标记。实际权限、标签和 worker 访问结果必须由部署者在目标环境验证。二进制启动成功后若升级中断，先保全现场和 WAL，再判断旧程序能否读取当前状态。 [独立节点源码检查](../docs/FULL_PROJECT_REVIEW.md#本次未闭环项)

节点事务在启动服务前保存配置意图和私有快照。显式 `--node-config` 与明确空节点分别保留原始配置和默认空配置。`recover --resume-initialization` 会核对事务快照和摘要，源文件路径可以已不存在。启动检查点之前，已导入的配置必须与快照相符。节点可能已启动时，兼容面板下发的监听参数可能已写回显式配置。续装会核对原快照和已记录的启动检查点，保留当前 root 私有配置，并用同一候选节点验证后再启动。快照或当前配置无法验证时保留现场。旧事务没有意图记录时先用原审阅版本及安装材料人工核对。若在面板配置发布前中断，用普通 `recover` 结束尚未激活的事务，再按原安装参数重试。正常提交或回滚后清理私有事务副本。强制杀进程或磁盘故障可能留下 root 私有的 `.pending.*` 或 `.completed.*`，先核对活动事务及版本指针再处理。

## 备份、恢复和回滚

独立 Laravel 命令 `php artisan backup:database` 仅转储当前 MySQL 或文件型 SQLite 数据库。它需要环境提供 `mysqldump` 或 `sqlite3` 及 `gzip`，备份写入 `panel/storage/backup`。保留生产数据的配对恢复请使用本节的 VPS 流程。改变为以前的代码版本前，核对节点签名、WAL 和数据库的写入兼容性。

独立菜单的监控入口只读，显示代理进程已建立的 TCP 套接字和已配置的 Xray Stats 数据。账号和设备的在线统计使用面板的受控连接清单。

独立协议菜单的配置快照写入 `/etc/vasmax/snapshots/install-*/`，清单最后落盘。回滚失败后可保留完整的该代目录检查。这个快照仅覆盖菜单操作涉及的配置、服务和核心程序，托管 VPS 更新备份另含 WAL 和面板数据。

备份格式 3 记录组件、必要文件和账本水位。先生成临时清单，通过完整性检查和同步后才发布 `SHA256SUMS`。`backup-check` 与 `restore` 共用完整性规则，核对必需成员、重复路径和摘要。WAL 必须是归档内的常规文件，水位须有有效日志 ID，本地 ACK 不得超过 WAL 末序号。空 WAL、损坏的首条检查点和历史空 ID 水位须保留原件并离线复核。新备份会核对 WAL 摘要，以及 SQL 导出前后的迁移清单和账本水位。水位变化会阻止封存。同一备份内能按核心和 `journal_id` 唯一匹配时，还检查节点 ACK ≤ 面板末序号 ≤ WAL 末序号。外接节点、匹配不唯一、WAL 尾段不完整，以及缺少 WAL 摘要或导出前后水位记录的历史格式 3，均需离线复核。实际导入的 SQL 和离线重放的 WAL 是最终配对依据。

备份目录内的 `SHA256SUMS` 可用于发现损坏。备份被替换时，攻击者也能重算该清单。应在可信主机封存时另存 `SHA256SUMS` 文件本身的 SHA-256，随受保护的保管记录保存。异地取回时可给 `backup-check` 和 `restore` 传入 `--manifest-sha256 SHA256`。不要把取回的归档内提供的摘要当作可信记录。只在隔离环境解包已确认来源的归档，并检查符号链接、硬链接和特殊文件。暂存只复制清单内的常规文件。历史格式缺少组件捕获清单时，须保留原件并按原部署范围离线复核。

升级和手动备份使用同一套停写、采集和封存步骤，文件保存在 `/var/lib/vasmax2/backups/`。面板子清单保留原格式，并在封存校验时与外层已核验的摘要比对。面板备份包含 MySQL 事务导出、Redis RDB、应用 storage 和环境文件。托管 Nginx 还封存站点配置、专用 ACME 目录和续期文件，或所配置的自备证书及私钥。外部反代的配置和证书要单独封存。节点备份包含默认配置、核心配置、控制 WAL、密钥、日志、程序、systemd 文件和核心摘要。发现独立子挂载或外置 MySQL／Redis 时停止自动备份。自定义节点路径、插件挂载和外部节点需纳入同一维护窗口。

手工修改托管站点后，备份会核对 `server_name`、`proxy_pass` 和 TLS 文件路径是否与 `panel.env` 一致，并核对备份时的证书和私钥是否匹配。使用外部 include、多组证书、客户端 CA 或其他由自己管理的反代依赖时，按外部反代方式准备单独的恢复件。封存、`backup-check` 和 `restore` 都核对网站归档的必需成员及类型。ACME 模式仅接受专用证书的当前链接和同一证书目录里的私钥复用链接，并检查续期文件。自备证书归档须包含证书和私钥两个常规文件。恢复点仍需在隔离环境核对站点依赖、证书有效性和 Nginx 配置。

新备份使用同一份 `panel.env` 快照采集和校对网站归档。备份期间如检测到面板环境文件变更，会停止封存。暂存时直接从归档读取站点配置，与快照配对校验。原站点文件和生产目录不参与暂存。历史备份沿用其记录的校验能力，并提示在隔离环境复核缺少配对记录的字段。

手动备份、升级和回滚在创建备份目录、写恢复事务及停写前检查可用空间。备份目录的估算包括节点和面板文件、展开后的 MySQL 导出以及 Redis 归档副本。Redis 运行时取数据卷大小和已用内存的较大值估算 RDB，已停止时按卷大小估算。

升级前会检查节点管理器与核心的运行状态。节点管理器停止但核心仍在运行时，拒绝进入切换。手动备份也会在停写前拒绝这一状态组合下的受管核心，因为恢复需要运行中的节点管理器重新校验凭据与策略。

Redis 数据卷与备份目录位于同一文件系统时，合计检查 `SAVE` 临时 RDB 和归档副本所需空间。位于不同文件系统时，分别检查数据卷能否容纳临时 RDB、备份目录能否容纳全部归档。每个受检文件系统在估算值之外留出 256 MiB。无法估算或空间不足时在停写前退出。预检后可用空间仍会变化。备份中途失败时会保留未封存目录并报告路径，可用 `backup-list` 和 `backup-check` 核对恢复点。

新版面板的 Supervisor 给 Horizon 70 秒收尾，面板容器停机宽限为 110 秒。Web 和调度先停止，Horizon 收到 `SIGTERM` 后处理在途任务。旧容器继续使用原有镜像和停机配置，升级停旧容器前仍应安排停写并等待队列排空。

`backup-info` 记录 UTC 时间、项目提交、部署范围、MySQL 版本和已安装核心摘要。`panel-migrations.tsv` 保存已运行迁移，`panel-flow-watermarks.tsv` 和 `panel-legacy-traffic-watermarks.tsv` 分别保存可用的 FlowCore 与兼容节点确认进度。新版 FlowCore 水位文件还包含 `packed_sequence`，归档块随 SQL 备份。`wal-*.json` 保存节点 WAL 的 ID、确认与末尾序号、策略版本、未结算意向和尾行状态。默认节点缓存包含在 `node-data.tar.gz` 中，自定义 `paths.cache` 需单独封存。`core-*.provenance.txt` 仅在已安装摘要与历史版本工件一致时随备份保留。只备份节点或只备份面板时，需要单独协调配对快照。备份在 root 私有目录以原格式保存，使用加密卷或独立密钥保护归档及异地副本。SQL 事务一致性要求相关表使用 InnoDB，并在全部写入方停写期间封存。 [MySQL 备份一致性](https://dev.mysql.com/doc/refman/8.4/en/backup-policy.html)

旧无批次接口现在在同一数据库事务内完成额度与统计写入，不再拆成三类队列任务；其日期以面板接收时间为近似，不是节点采样时间。已经序列化到队列的历史任务仍可由旧队列处理，须在启用 FlowCore 前停止所有旧上报、等待在途旧请求结束、排空 `traffic_fetch` 与 `stat`，再核查失败任务和账目。历史任务与重置落在同一天、无法确定归属时，保留失败任务供核对；切换标记写入后，迟到的旧任务也会失败而不是修改账目。不要盲目重试或清空失败队列。上述变更不为无批次客户端补造幂等键，响应丢失仍可能触发重发。

### 兼容节点迁移

`LEGACY_COMPAT` 无法保证离线到期。即使订阅已停止，旧凭证也可能继续使用。将旧入口隔离并确认核心停止接受连接，保留待发流水；无法接管的机器按未撤销处理，先在可控网络边界隔离。重新上线后先同步完整名单，核对旧配置、进程和回执，再开放服务。传统拉取没有签名执行回执时须人工确认。启用日/月配额前必须完成迁移。

先安排维护窗口。先升级面板，再配套升级节点和补丁核心。严格开关开启或设置日/月限额时，旧节点会暂停获得相关账号的授权，直至新版签名协商及回执完成。签名只能确认持有节点密钥的一方作出了声明，还须核对已安装的核心工件。分别轮换节点签名密钥、账号代理凭证（管理员 `user/resetSecret` 同时更换订阅令牌和 UUID）和各设备凭证，重新分发链接。单独改 Web 密码或刷新链接不能撤销旧核心已加载的凭证。按下述步骤完成计量切换，设置 `node_heartbeat.flow_control: true`，核对签名心跳、`STRICT_MANAGED`、当前凭证和有效租约、零待关闭连接。旧签名密钥不能退回普通令牌拉取。同一签名密钥协商绑定租约后，旧版策略请求会收到 HTTP 409。密钥轮换后须重新协商。已有 WAL 或对应锁时，管理器也会阻止关闭流控后通过普通核心安装、更新、回滚或 GeoData 重启该核心。恢复运行状态时，即使核心摘要文件缺失，只要保留 WAL 或锁，就必须经管理器核验，恢复脚本不会直接启动该核心。保留 WAL 和版本水位。

切换兼容计量到 FlowCore 时，先隐藏或排空旧节点，停止旧写入方，核对旧流量作业及本地待发队列。排空后保持停写，比较面板收据顺序和本地最后批次。新版兼容节点会在私有 `legacy-traffic/traffic-ledger.json` 保留 `legacy_acked_payload`（Base64 编码的原始 JSON）及已确认采样终点 `legacy_acknowledged_through`。待发 `pending` 和延后采样 `deferred` 都须为空。不要把面板接收时间当采样终点。

用面板容器内的 `php artisan vasmax:confirm-traffic-cutover NODE_ID UTC_SECOND --writers-stopped-and-reconciled` 固定对账边界。`UTC_SECOND` 应晚于核验的所有采样终点且不得晚于当前时间。存在兼容批次时，还须把最后批次原始 JSON 通过私有文件 `--legacy-proof=/绝对路径` 或通过容器标准输入 `--legacy-proof-stdin` 提交。面板按已存收据核对原始字节 SHA-256、批次 ID、序号和采样终点。最后一个兼容序号不一定有最晚采样时间。旧收据未保存所有采样终点时，切换时间还必须晚于最大兼容收据接收时间加 300 秒（旧接口允许的时钟偏差）；这是保护边界，不是实测采样时间。证明缺失或无法归属的历史继续显示待对账。旧 `traffic.json` 和旧收据原样保留。确认完成后再启用 FlowCore；使用全新节点 ID 时保留旧节点及其历史。

### 恢复暂存与版本回滚

首次安装在面板配置发布后中断时，先解决终端报告的问题，再从原安装目录执行 `sudo bash ./install.sh vps recover --resume-initialization`。已有管理员时，使用可登录的完整权限管理员及其当前密码。网页改密后请用新密码，续装不会重置密码或取消首次改密要求。仅节点模式在进入节点切换阶段后也可用同一命令续装。续装核对封存的安装前状态、同一提交的候选工件和当前 WAL，发现不符时保留现场。若切换前或面板配置发布前中断，并且终端提示有未完成事务，先用普通 `vps recover` 结束事务，再按原参数安装。若还未创建事务，重跑原安装命令即可。

仅节点首装在写入 `VasmaX.service` 后、启动节点前中断时，也可以用普通 `vps recover` 恢复安装前的服务状态。若 systemd 尚未识别该单元，恢复会先核对封存记录和磁盘上的单元内容，再重载 systemd。已有配置和 WAL 按原规则保留。

先按[更新及日常操作](#更新及日常操作)设置固定入口。`MANIFEST_SHA256` 须取自封存时另行保管的 64 位小写十六进制摘要。下列命令各自独立，暂存后无需执行回滚或事务恢复。

```sh
sudo bash "$VPS_INSTALLER" vps backup-check "$BACKUP_ID" --manifest-sha256 "${MANIFEST_SHA256:?需要独立摘要}"
sudo bash "$VPS_INSTALLER" vps restore "$BACKUP_ID" --manifest-sha256 "${MANIFEST_SHA256:?需要独立摘要}"
sudo bash "$VPS_INSTALLER" vps rollback "$TARGET_COMMIT" --confirm-recovery-compatibility
sudo bash "$VPS_INSTALLER" vps recover
```

- `VERIFIED` 表示完整清单与外部摘要匹配，清单覆盖的元数据绑定请求的备份 ID。操作人仍须确认摘要来自独立可信渠道。
- `UNVERIFIED` 表示没有独立摘要或历史清单未绑定 ID。`backup-check` 可检查内部一致性，`restore` 默认拒绝。人工确认仅供隔离核查时，可用 `sudo bash "$VPS_INSTALLER" vps restore "$BACKUP_ID" --stage-unverified`。仍须保留原件，不得导入活动服务。
- `REJECTED` 表示拒绝操作。摘要冲突、缺项或水位冲突不能用人工暂存选项绕过。`STAGED` 仅表示已复制和复核。`RESTORE_READY` 只由操作人在隔离环境完成来源、实际 SQL、WAL 重放和凭证配对核验后判定，脚本不自动授予。
- 若暂存目录已发布但操作中断，使用原备份 ID 和独立摘要重新执行 `restore`。只有现有恢复点的清单与全部成员重新通过校验才会显示 `STAGED`。发现冲突会保留两份数据，不覆盖恢复点。
- `recover` 处理未完成的部署事务。切换前中断时，先核对停写前保存在事务目录的服务状态摘要。已开始切换或缺少服务摘要时，须验证封存清单与事务的配对关系。旧事务缺少独立记录时须提供 `recover --manifest-sha256 "$MANIFEST_SHA256"`。未封存且没有可信服务记录时保留现场，离线核对原服务状态。本机记录依赖受信任的主机，不能替代异地保管。

执行前把 `VPS_INSTALLER` 设为已审阅、包含现有账本检查的 `install.sh` 完整路径，并设置 `BACKUP_ID` 或 `TARGET_COMMIT`。回滚后继续使用这个固定路径执行启动、更新和恢复，`current` 会指向旧版本。本版安装器会检查目标源码清单内的 `deploy/lease-protocol`。首个支持绑定租约的提交 `3472133` 按完整 SHA 识别。节点存在 WAL 或锁、面板数据库保留已协商绑定租约的标记时，对应组件不能切换到未声明支持的旧版。此检查也覆盖用 `update --commit` 选择旧提交的情况。有 WAL 或锁时，固定新版入口执行 `start`、`restart` 会先比对活动版本与已安装节点和核心工件。旧版无法通过时请保留账本，先升级到已核验的配套版本。声明只表明源码协议，不能替代运行时核验。恢复已写入 WAL 的节点前还要比对恢复件内的管理器、两套核心与历史工件，并核对有 WAL 的核心摘要和历史服务文件中的控制套接字、账本路径。若无可验证的历史版本，保留现场并在隔离环境核对。`restore` 仅复制封存清单内的常规文件，复核摘要和归档目录后发布到 `/var/lib/vasmax2/restore-points/`。更新事务未完成时仍可用已审阅的入口暂存恢复件，不导入活动数据库。数据恢复先在隔离环境验证，将同个恢复点的 SQL 导入专用 MySQL、按照 Redis 运行版本和 AOF 策略正确导入 RDB，再验证配对的环境密钥、面板数据和节点 WAL。禁止把旧 WAL 直接合并到新账本。 [面板数据恢复流程](../panel/docs/vasmax/deployment.md#备份与恢复)

当旧版本与最新数据兼容时，`rollback` 切到本机已有且符合当前来源校验的历史工件和面板镜像。回滚在补装系统依赖前检查兼容性确认及目标版本。早期缺少制品来源文件的节点版本需要先在隔离环境重新核对工件。已开始迁移或新节点可能写入 WAL 后，失败处理会尝试停止写入并保留事务。核对数据库迁移状态、签名协议以及 WAL 格式，确认旧程序可以安全读写当前数据后使用 `recover --confirm-recovery-compatibility`。首次初始化已写入数据库时用 `recover --resume-initialization` 和原管理员凭据继续事务。续装失败沿用同一停写处理并保留恢复记录。若版本指针尚未建立，从原安装使用的已审阅 checkout 执行 `recover`。若卸载中断，使用 `status` 查看状态并重试 `uninstall`。 [恢复演练与核对顺序](../docs/VPS_ACCEPTANCE.md#数据恢复演练)

历史连接或流量收据首次归档后，回滚目标面板须识别对应的归档表。数据库一旦加入日/月未归属列，目标也须支持新版周期计量。若已有 FlowCore 账本、切换边界或兼容流量收据，目标也须识别对应数据。数据库运行时，回滚会在停写前检查，并在选择面板镜像前复核。数据库原本停止时，在启动存储服务后检查。带节点的回滚在停写后，用核验过的两版节点工件离线读取当前 WAL 并比较水位。回滚、可能写入 WAL 后的版本恢复及节点已切换的首装续装，还会核对停写时已封存的 WAL 身份，拒绝末序号、ACK 或策略版本回退。该下界无法证明封存之后没有丢失尾段。兼容性复核失败时保留数据和未完成事务；读取成功仍须核对数据库、节点协议和收据边界。Docker 自动重启沿用之前的容器配置，数据库结构或快照变更应在面板保持停写时进行，并通过已审阅的安装器启动。确需使用更早版本时，从目标支持的同一封存恢复点还原数据库及节点 WAL，并核对恢复点之后的流量。归档迁移中断后可重试已审阅的更新，迁移会续做未完成的建表或加索引步骤。遇到不匹配的表结构时先核对备份和实际结构，保留归档表及流量回执。 [FlowCore 保留和恢复规则](../panel/docs/vasmax-flow-journal.md)

## 常见失败

- **下载节点或 `.sha256` 返回 404**：旧版 `install.sh install` 或安装菜单依赖 GitHub Release。完整源码目录使用 `sudo bash ./install.sh vps`，向导从当前提交准备工件。显式 `vps install` 可按上文传入 `--commit`，以免依赖稳定标签。仍要用旧入口时，请选择确实发布了当前架构的二进制和摘要的 Release，或提供本地已核验工件。
- **GitHub 拉取失败**：检查 VPS 到 GitHub 的 HTTPS 连通性和目标提交。仍使用 SSH 时，检查 Deploy Key 所属仓库、SSH Agent 和已校验的主机公钥。已部署的源码不会被直接覆盖。
- **端口或服务冲突**：先确认资源归属。面板端口 7001 或同名 Compose、卷、网桥属于其他项目时会停止。节点仅接管可验证归属的标准路径。
- **面板启动后无法登录**：使用域名和有效 HTTPS。检查实际转发来源是否在精确的网桥信任列表内，Nginx 是否覆盖而非附加外部转发头。
- **订阅暂无可用节点**：检查签名回执、租约、账号和设备状态、核心类型、授权节点与 HTTPS。systemd 已启动只表示本机进程状态。
