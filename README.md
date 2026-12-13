# VasmaX2

VasmaX2 是供少量成员自托管的非商业个人 VPN。VasmaX Linux 节点和 Xboard-Plus 面板位于同一个仓库。Laravel 管理账号、设备、订阅和节点策略。Go 节点同步凭证并转交策略。受控代理核心执行精确断连、限速、配额和连接级计量。

## 一台 VPS 安装面板和节点

下面以全新 VPS、单域名和 Hysteria2 为例，安装一个已审阅的固定源码提交。下面示例使用 `3033486c735c39a0d490786052bedac0289c955a`，它不是已完成生产验收的版本；改用其他提交时，下载地址和安装命令必须一起替换。示例域名 `vpn.example.com` 换成你自己的。

### 1. 准备 VPS 和域名

- 准备带 systemd 的 Linux VPS，预装 Docker Engine 28.3.3 或更新的受维护正式版及 Docker Compose 插件，并启动 Docker。同机安装要求至少 12 GiB 可用磁盘空间，另行检查 Docker 数据盘。Go 需要 1.21 或更新版本，系统软件源版本满足要求时可由安装器补装。 [安装 Docker](https://docs.docker.com/engine/install/) · [VPS 基础要求](deploy/VPS.md#初次准备)
- 在域名控制台添加 **A 记录**，把 `vpn.example.com` 指向 VPS 公网 IPv4。只有公网 IPv6 可用时才加 **AAAA**。如使用 Cloudflare，设置为 **仅 DNS**。等解析生效后开始安装。
- 在云安全组和已启用的 VPS 防火墙放行 **TCP 80、443** 和 **UDP 8443**。80 用于签发和续期，443 用于网站，8443 用于 VPN。面板内部端口、MySQL 和 Redis 留在私网或回环。 [HTTPS 验证方式](https://letsencrypt.org/docs/challenge-types/#http-01-challenge)

### 2. 创建 GitHub 只读令牌

在 GitHub 打开 **Settings → Developer settings → Personal access tokens → Fine-grained tokens → Generate new token**。资源所有者选 `koajsj`，仓库范围选 **Only select repositories** 并只勾选 `vasmax2`，权限设为 **Contents → Read-only**，设置有效期后生成令牌。只在下方隐藏输入提示中粘贴令牌。 [GitHub 操作说明](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens#creating-a-fine-grained-personal-access-token)

### 3. 下载启动源码并上传

在电脑浏览器登录有权限的 GitHub 账号，下载 [固定提交的源码压缩包](https://github.com/koajsj/vasmax2/archive/3033486c735c39a0d490786052bedac0289c955a.tar.gz)。将下载的文件改名为 `vasmax2.tar.gz`，通过 SFTP 上传到 VPS 登录用户的主目录。用电脑终端上传也可以，先替换 `VPS_USER` 和 `VPS_IP`。

```bash
scp ~/Downloads/vasmax2.tar.gz VPS_USER@VPS_IP:vasmax2.tar.gz
```

### 4. 在 VPS 上安装固定版本

在 VPS 终端解压到新目录，并登记 GitHub 令牌。输入令牌时屏幕不会显示字符，验证通过后会保存为仅 root 可读的文件。

```bash
chmod 600 "$HOME/vasmax2.tar.gz" &&
  mkdir -m 700 "$HOME/vasmax2-install" &&
  tar -xzf "$HOME/vasmax2.tar.gz" -C "$HOME/vasmax2-install" --strip-components=1 &&
  cd "$HOME/vasmax2-install" &&
  sudo bash ./install.sh vps github-auth --install-deps
```

留在解压目录，替换命令里的域名，再运行安装。系统工具可由安装器补装，面板数据库会在首次安装时初始化。

```bash
sudo bash ./install.sh vps install --mode all \
  --commit 3033486c735c39a0d490786052bedac0289c955a \
  --panel-domain vpn.example.com --vpn-protocol hysteria2 \
  --install-deps --allow-panel-migrations
```

按终端提示为首位管理员设置用户名和强密码，用户名无需邮箱。如果安装器无法从网卡识别公网地址，按提示填写云控制台显示的 IP。安装器会配置 Nginx、申请 HTTPS 证书、设置自动续期并登记本机 VPN 节点。 [安装条件与常见问题](deploy/VPS.md)

### 5. 检查 HTTPS 并创建普通用户

安装完成后，在 VPS 终端检查 HTTPS。

```bash
sudo bash /var/lib/vasmax2/current/install.sh vps verify-https
```

在自己的浏览器打开 `https://vpn.example.com/admin/`，用刚设置的管理员账号登录。在左侧打开 **首次设置**，输入安装终端显示的一次性代码。代码过期或未显示时，在 VPS 终端运行 `sudo bash /var/lib/vasmax2/current/install.sh vps setup-code` 领取新代码。

等页面显示 **节点已确认**，点击 **创建第一个用户**。填写用户名，设置或生成初始密码，分配 **个人 VPN** 访问策略，并把初始密码私下交给使用者。以后可以在 **用户管理 → 添加用户** 建号。

### 6. 登记设备并导入订阅

用普通用户打开 `https://vpn.example.com/`，按提示修改初始密码，再用新密码登录。进入 **设备管理 → 登记设备**，填写设备名称、选择类型后保存。等节点同步显示 **节点已应用**，点击 **查看设备订阅**，选择客户端支持的 Hysteria2 订阅格式，复制链接或扫描二维码导入。订阅链接和二维码按设备私下保管。

回到管理后台的 **首次设置**，点击 **重新检查**，再点 **完成设置**。若设备仍在等待，先检查管理后台的节点状态和配置回执。 [设备订阅说明](panel/docs/vasmax/subscription-center.md)

## 项目结构

| 路径 | 内容 |
| --- | --- |
| `cmd/`、`internal/`、`pkg/` | VasmaX Go 节点、协议、同步与 systemd 安装 |
| `panel/` | Laravel 后端、React/TypeScript/Shadcn/Tailwind CSS 管理中心、Blade/Alpine.js/Tailwind CSS 个人中心 |
| `flowcore/`、`cores/` | 代理流控制、预写日志、核心版本锁和补丁 |
| `deploy/`、`scripts/`、`.github/workflows/` | 部署说明、核心制品脚本及手动构建工作流 |
| `docs/`、`panel/docs/` | 迁移来源、节点说明、原面板文档及前两轮交付记录 |

## Web 管理中心和个人中心

管理员从网站的 `/admin/` 创建账号、设置或生成初始密码、重置用户密码、管理设备及其凭证、分配协议和节点、设置配额和速率，以及查询在线连接、域名统计和节点回执。单连接、设备和账号断连分别验证归属和范围。需要禁止重连时，封禁或停用账号，或撤销设备凭证。离线、部分执行、过期和无回执都有独立状态。

React 管理中心提供访问策略、账号与设备管理、插件、管理员角色和系统配置。原管理路径进入 React，首页进入 Blade 账户中心。 [前端架构](docs/FRONTEND_ARCHITECTURE.md) [非商业化架构](docs/NON_COMMERCIAL_ARCHITECTURE.md) · [统一能力矩阵](docs/CAPABILITIES.md)

用户从网站首页登录、修改 Web 密码、管理设备、查看流量，以及复制或扫描订阅链接。新普通账号可仅使用用户名，原有邮箱账号继续兼容。只有持有有效一次性邀请码的用户可在网页注册；旧注册 API 仍关闭。Web 登录密码、代理凭证与订阅令牌分别管理。

管理员可在「用户管理 → 注册邀请码」签发一次性邀请码，可选预分配访问策略。邀请码有效期为 24 小时，使用前可撤销。生成后请在当前页面复制并私下交付。清除显示或离开页面后，管理端无法再次读取原码。关联策略已归档时，请撤销旧码并按现行策略签发新码。使用者在 HTTPS 登录页点击「有邀请码？注册账号」，填写邀请码、用户名和自设密码，无需邮箱。注册成功后用用户名和密码登录。未分配访问策略时，请管理员先开通代理权限，再获取设备订阅。

账号与设备的订阅链接只用于下载。普通重置会撤回旧链接，但不踢掉已导入配置的设备。「封锁并撤权」会吊销 Web 会话，轮换账号订阅与代理凭据、停用设备凭据；解封后旧配置不会恢复。离线与旧节点存在传播延迟，以节点回执和连接状态为准。用户限速以 Mbps 设置，流量配额以十进制 GB 编辑（后台按字节保存）；配额耗尽只停代理，不停用网页登录。

## 数据来源

本地审计修订的源码范围、修复和待验收项见 [静态审计报告](AUDIT.md)。更新既有严格托管部署时，先升级面板并应用所需迁移，再同步升级节点管理器和补丁核心，等待节点重新确认租约，再核对订阅和节点状态。

托管 Xray 的 VLESS、VMess、Trojan 和托管 sing-box 的 Hysteria2、TUIC、AnyTLS、SOCKS、Naive 走受控代理路径。支持设备身份证明的协议由面板单独标记。注册设备、已观测在线设备与连接、未覆盖节点分开显示。托管流量按各核心适配器的写入结果计量。Xray 已确认的端点写入按方向单列，其他路径仍使用管道口径。可确认归属目标的域名计入相应域名，其余归入 UNKNOWN。域名审计不读取 HTTPS 内容。 [流量控制协议](flowcore/README.md) · [面板流量台账](panel/docs/vasmax-flow-journal.md)

## 安装和维护

首次安装可按上方的 [同机部署步骤](#一台-vps-安装面板和节点) 固定源码提交。也可从已审阅的源码运行 `sudo bash ./install.sh vps` 进入安装向导，选择同机、仅节点或仅面板。 [个人 VPN 安装](docs/PERSONAL_VPN_SETUP.md) · [网站地址与 HTTPS](docs/WEB_ACCESS_SETUP.md)

私有仓库可用仅限此仓库的 GitHub 只读令牌或 Deploy Key。管理端显示最近核验的运维状态，系统更新、备份、回滚和恢复在服务器终端使用[固定新版安装器](deploy/VPS.md#更新及日常操作)。回滚后 `current` 指向旧版。恢复前从独立可信渠道取回封存时保存的清单摘要。 [VPS 安装与维护](deploy/VPS.md) · [低配 VPS 配置](docs/LOW_RESOURCE_VPS.md) · [候选发布说明](docs/RELEASE_CANDIDATE.md)

逐文件盘点和静态检查见 [审查覆盖报告](docs/AUDIT_COVERAGE.md)，部署打包范围和体积见 [仓库体积报告](docs/REPOSITORY_SIZE_REPORT.md)。独立节点升级后要重新生成已有运行配置和 Nginx 片段，再核对回环监听与订阅读取权限。严格托管节点使用签名账本。

节点工件与项目提交、上游版本、工具链、FlowCore 协议及补丁摘要绑定。恢复点记录 MySQL 版本、已应用迁移和可用的 WAL 水位。正式使用前在隔离环境按 [VPS 运行验收手册](docs/VPS_ACCEPTANCE.md) 完成安装、升级和数据恢复演练。

使用 [部署说明](deploy/README.md) 安装面板及 Linux 节点。面板从本地 `panel/` 上下文打包，PHP 与前端依赖分别锁定在 `composer.lock` 和 `package-lock.json`。Web 容器使用非 root 用户，数据库与 Redis 通过私网连接。节点继续由 systemd 管理。受控模式每个逻辑节点使用一个已锁定的核心。已有站点先升级面板再升级节点。启用严格模式前完成旧凭证和流量台账交接。生产账户、管理和订阅入口要求 HTTPS，并由面板信任明确配置的反代地址。

[VERSION](VERSION) 标识产品版本，现有节点 `--version` 接口保持可用，面板另记录源码修订，Web 资源由同一修订的 Vite manifest 标识。推送到 `main` 或提交拉取请求会触发静态检查，包括 TypeScript 无输出类型检查和 Composer 锁一致性检查。候选二进制和镜像构建由维护者手动触发，Release 仍需独立验收和发布。

[组件许可证](LICENSES.md) · [上游与依赖记录](docs/UPSTREAMS.md) · [原面板文档](panel/README.md) · [前两轮交付记录](panel/docs/vasmax/delivery.md)
