# VasmaX2

给自己和家人朋友用的自托管 VPN。一台 VPS 可以同时运行网站后台和 VPN 节点。管理员建号，使用者登录后登记设备，把订阅导入客户端就能连接。

## 一键安装

- 准备一台带 systemd 和 Git 的 Linux VPS，同机安装至少预留 12 GiB 磁盘。Docker 和 Go 的要求见 [VPS 部署要求](deploy/VPS.md#初次准备)。
- 把域名的 **A 记录** 指向 VPS 的公网 IPv4。有可用公网 IPv6 再加 **AAAA**。使用 Cloudflare 时设为 **仅 DNS**。
- 在 VPS 防火墙和云安全组放行 **TCP 80、443** 和 **UDP 8443**。8443 是默认 Hysteria2 端口。 [DNS 与 HTTPS 配置](docs/WEB_ACCESS_SETUP.md)

SSH 登录 VPS，复制这一行。公开仓库无需 GitHub 账号或令牌。

```bash
git clone --depth 1 --branch main https://github.com/koajsj/vasmax2.git "$HOME/vasmax2" && sudo bash "$HOME/vasmax2/install.sh" vps
```

同机安装时，部署模式和 VPN 协议按回车使用默认值。按提示确认初始化数据库并输入域名。你可以在终端设置管理员账号和密码，也可以选择到网站设置正式密码。向导会配置 HTTPS、登记本机节点，并在需要安装系统依赖或 Docker 时询问。 [安装向导详解](docs/PERSONAL_VPN_SETUP.md#3-完成安装向导)

向导固定使用本次拉取的提交。如果源码已拉取且还未开始切换，重试用 `sudo bash "$HOME/vasmax2/install.sh" vps`。提示有未完成的事务时，按[续装说明](deploy/VPS.md#恢复暂存与版本回滚)处理。

**下载 VasmaX 时遇到 404？** `install.sh install` 和旧安装菜单需要已上传的 GitHub Release 工件。在 VPS 上用上面带 `vps` 的命令从源码安装，无需等待 Release。已经拉取仓库时直接运行重试命令。只装节点就选择 `node`。

### 先准备程序，稍后设置域名和密码

如果域名还没准备好，先在 VPS 拉取仓库，再进入源码目录运行下列第一条命令。两次都选相同模式，同机安装直接回车选择 `all`。

```bash
sudo bash ./install.sh vps prepare  # 先准备程序和镜像
sudo bash ./install.sh vps          # 域名就绪后，回到同一源码目录运行
```

第一步完成后可以退出 SSH。保留源码目录和当前提交。等域名的 DNS 指向 VPS 后，再运行第二条命令，按提示确认初始化、输入域名并选择 VPN 协议。 [分步安装说明](docs/PERSONAL_VPN_SETUP.md#2-拉取源码并启动向导)

**想在浏览器设置密码？** 在终端看到「在网站里设置正式管理员密码？」时输入 `y`。私下保存终端显示的临时用户名和密码。HTTPS 启用后，打开 `https://你的域名/account` 用临时凭据登录。页面会要求你修改密码。改完后去 `https://你的域名/admin/`，用同一个用户名和新密码登录，继续后台的 **首次设置**。

## 登录并连接 VPN

1. **管理员建号。** 打开 `https://你的域名/admin/`，用安装时创建的管理员登录。打开 **首次设置**，输入安装终端显示的一次性代码。点击 **重新检查**，直到显示 **节点已确认**，再点 **创建第一个用户**。选择「个人 VPN」访问策略，把初始密码私下交给使用者。
2. **使用者登记设备。** 打开 `https://你的域名/` 登录。按提示修改初始密码，再用新密码登录。在 **设备管理** 填设备名称和类型，点击 **登记设备**。
3. **导入订阅并连接。** 等设备显示 **节点已应用**，点击 **查看设备订阅**。例如使用支持 Hysteria2 的 Mihomo 客户端时，在 **Mihomo / Clash Meta** 那一行点击 **复制链接**。在客户端的订阅或配置管理里选择从 URL 导入。支持扫码导入订阅的客户端也可扫描同一行的二维码。更新配置后选择节点连接。每台设备用自己的订阅链接，链接和二维码都要私下保管。
4. **完成首次设置。** 回到管理后台，点击 **重新检查 → 完成设置**。以后在 **用户管理** 直接添加成员，或签发一次性邀请码。持码的人可在用户登录页点击 **有邀请码？注册账号**，自行设置用户名和密码。邀请码 24 小时内有效。

**代码没显示、用过或过期？** 在 VPS 重新领取，回后台输入。

```bash
sudo bash /var/lib/vasmax2/current/install.sh vps setup-code
```

**订阅一直等待？** 在后台检查节点是否在线、账号是否分配了「个人 VPN」策略，以及设备凭证是否有节点回执。若客户端更新订阅时返回 503，先在订阅中心刷新目录，再核对客户端格式、协议支持和节点状态。 [设备订阅说明](panel/docs/vasmax/subscription-center.md)

## 日常使用与维护

- **修改安装后的设置。** 在后台的 **用户管理** 调整用户配额和设备上限，在 **节点管理** 编辑节点并核对同步状态。用户可在 **账户安全** 改密码，在 **设备管理** 停用丢失的设备。网站域名、证书和 VPS 资源档位按运维文档调整，升级会沿用现有配置。 [更换域名与证书](docs/WEB_ACCESS_SETUP.md#7-域名更换与代理回滚) · [调整资源档位](docs/LOW_RESOURCE_VPS.md)
- 更新或回滚前先备份，按运维手册使用固定的新版安装器。异地恢复需要独立保存的清单摘要。 [更新、备份与恢复](deploy/VPS.md#更新及日常操作)
- 首次安装中断后回到原安装目录。还在检查环境、拉取或准备安装文件时中断，可以重跑原命令。若终端提示有未完成事务，按提示执行 `sudo bash ./install.sh vps recover` 或 `sudo bash ./install.sh vps recover --resume-initialization`。已创建管理员时使用同一个账号和密码。 [续装与回滚](deploy/VPS.md#恢复暂存与版本回滚) · [常见故障](deploy/VPS.md#常见失败)
- 仅节点、仅面板、低配 VPS 和自定义反代见进阶文档。 [部署目录](deploy/README.md) · [资源档位](docs/LOW_RESOURCE_VPS.md) · [网站配置](docs/WEB_ACCESS_SETUP.md)

## 项目结构

| 路径 | 内容 |
| --- | --- |
| `cmd/`、`internal/`、`pkg/` | Go 节点和同步管理 |
| `panel/` | Laravel API、React 管理后台和 Blade 用户中心 |
| `flowcore/`、`cores/` | 代理流控制、WAL 和核心补丁 |
| `deploy/`、`docs/` | VPS 部署脚本和使用文档 |

[组件许可证](LICENSES.md) · [上游和依赖](docs/UPSTREAMS.md) · [源码审计](AUDIT.md) · [候选版验收状态](docs/RELEASE_CANDIDATE.md)
