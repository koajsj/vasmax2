# VasmaX2

给自己和家人朋友用的自托管 VPN。一台 VPS 可以同时运行网站后台和 VPN 节点。管理员建号，使用者登录后登记设备，把订阅导入客户端就能连接。

## 一台 VPS 安装面板和节点

### 1. 准备 VPS、域名和客户端

- 准备一台带 systemd 的 Linux VPS。面板和节点同机安装至少预留 12 GiB 磁盘，并检查 Docker 数据盘的空间。提前装好并启动 Docker Engine 28.3.3 或更高的受维护版本，安装 Compose 插件。节点源码构建需要 Go 1.21 或以上作为引导工具链。 [部署要求与 Docker 安装选项](deploy/VPS.md#初次准备)
- 在域名控制台将域名的 **A 记录** 指向 VPS 公网 IPv4。有可用的公网 IPv6 再加 **AAAA**。如果用 Cloudflare，先设为 **仅 DNS**。
- 在 VPS 防火墙和云安全组放行 **TCP 80、443**（网站和证书）与 **UDP 8443**（默认 Hysteria2）。准备支持 Hysteria2 的客户端。 [DNS 与 HTTPS 配置](docs/WEB_ACCESS_SETUP.md)

### 2. 准备源码和 GitHub 凭据

在电脑上登录 GitHub，下载 [固定提交的源码包](https://github.com/koajsj/vasmax2/archive/bdf671e112e90f3c8fbfd1aeb2d4219dadd2e85f.tar.gz)。改名为 `vasmax2.tar.gz`，用 SFTP 上传到 VPS 登录用户的主目录。换版本时把下载地址和下面命令里的提交号一起换成你核对过的同一版本。

在 GitHub 创建 **Fine-grained personal access token**，范围只选 `koajsj/vasmax2`，权限选 **Contents → Read-only**。安装器用它从私有仓库重新获取指定版本。 [GitHub 凭据设置步骤](docs/PERSONAL_VPN_SETUP.md#2-给-vps-开通私有仓库的只读访问)

### 3. 在 VPS 上运行安装

SSH 登录 VPS，复制下面第一段。安装器提示时粘贴令牌，终端会隐藏输入。

```bash
chmod 600 "$HOME/vasmax2.tar.gz" &&
  mkdir -m 700 "$HOME/vasmax2-install" &&
  tar -xzf "$HOME/vasmax2.tar.gz" -C "$HOME/vasmax2-install" --strip-components=1 &&
  cd "$HOME/vasmax2-install" &&
  sudo bash ./install.sh vps github-auth --install-deps
```

在同一个终端，把 `vpn.example.com` 换成自己的域名，再运行下面的命令。它会从系统软件源补装所需工具、初始化面板数据库、申请 HTTPS 证书并登记本机节点。按提示创建管理员用户名和强密码，用户名无需邮箱。遇到公网 IP 提示时，填云控制台显示的地址。

```bash
sudo bash ./install.sh vps install --mode all \
  --commit bdf671e112e90f3c8fbfd1aeb2d4219dadd2e85f \
  --panel-domain vpn.example.com --vpn-protocol hysteria2 \
  --install-deps --allow-panel-migrations
```

安装结束后，从自己的电脑或手机打开 `https://你的域名/` 和 `https://你的域名/admin/`。网站打不开时，可在 VPS 上执行下面的命令，核对证书和两个入口。

```bash
sudo bash /var/lib/vasmax2/current/install.sh vps verify-https
```

## 登录并连接 VPN

1. **管理员建号。** 打开 `https://你的域名/admin/`，用安装时创建的管理员登录。打开 **首次设置**，输入安装终端显示的一次性代码。点击 **重新检查**，直到显示 **节点已确认**，再点 **创建第一个用户**。选择「个人 VPN」访问策略，把初始密码私下交给使用者。
2. **使用者登记设备。** 打开 `https://你的域名/` 登录。按提示修改初始密码，再用新密码登录。在 **设备管理** 点击 **登记设备**，给手机或电脑起个容易识别的名字。
3. **导入订阅并连接。** 等设备显示 **节点已应用**，点击 **查看设备订阅**。选客户端支持的格式，复制订阅链接或扫描二维码导入。在客户端选择节点并连接，确认能正常访问。每台设备用自己的订阅链接，链接和二维码都要私下保管。
4. **完成首次设置。** 回到管理后台，点击 **重新检查 → 完成设置**。以后在 **用户管理** 直接添加成员，或签发一次性邀请码。持码的人可在用户登录页点击 **有邀请码？注册账号**，自行设置用户名和密码。邀请码 24 小时内有效。

**代码没显示、用过或过期？** 在 VPS 重新领取，回后台输入。

```bash
sudo bash /var/lib/vasmax2/current/install.sh vps setup-code
```

**订阅一直等待？** 在后台检查节点是否在线、账号是否分配了「个人 VPN」策略，以及设备凭证是否有节点回执。网页可访问、订阅能导入、VPN 能转发是三个需要分别确认的环节。 [设备订阅说明](panel/docs/vasmax/subscription-center.md)

## 日常使用与维护

- 用户在 **账户安全** 修改 Web 密码，在 **设备管理** 停用或删除丢失的设备。管理员可在后台查看节点同步状态和流量。 [功能与计量范围](docs/CAPABILITIES.md)
- 更新或回滚前先备份，按运维手册使用固定的新版安装器。异地恢复需要独立保存的清单摘要。 [更新、备份与恢复](deploy/VPS.md#更新及日常操作)
- 安装中断时先看终端输出，仍有未完成事务时按手册选择恢复或续装。 [常见故障](deploy/VPS.md#常见失败) · [隔离环境验收](docs/VPS_ACCEPTANCE.md)
- 仅节点、仅面板、低配 VPS 和自定义反代见进阶文档。 [部署目录](deploy/README.md) · [资源档位](docs/LOW_RESOURCE_VPS.md) · [网站配置](docs/WEB_ACCESS_SETUP.md)

## 项目结构

| 路径 | 内容 |
| --- | --- |
| `cmd/`、`internal/`、`pkg/` | Go 节点和同步管理 |
| `panel/` | Laravel API、React 管理后台和 Blade 用户中心 |
| `flowcore/`、`cores/` | 代理流控制、WAL 和核心补丁 |
| `deploy/`、`docs/` | VPS 部署脚本和使用文档 |

[组件许可证](LICENSES.md) · [上游和依赖](docs/UPSTREAMS.md) · [源码审计](AUDIT.md) · [候选版验收状态](docs/RELEASE_CANDIDATE.md)
