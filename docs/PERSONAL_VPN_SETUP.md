# 在一台 VPS 上安装个人 VPN

管理端区分带签名身份的当前节点流量与原协议 ID 的历史统计。选择不同核心时对照其计量边界。 [能力矩阵](CAPABILITIES.md#核心与协议)

## 1. 准备 VPS 和域名

使用带 systemd 和 Git 的 Linux VPS。同机模式需要 Docker Engine 28.3.3 或更新的受维护正式版、Docker Compose 插件，以及 Go 1.21 或更新的正式版引导工具链。一键安装可临时下载项目锁定的 Go 官方归档并校验 SHA-256。使用交互向导时，源内版本过低需先从可信来源准备合格的 Go。 [VPS 安装与维护](../deploy/VPS.md#初次准备) · [Go 工具链](https://go.dev/doc/toolchain)

把域名的 A 记录设为 VPS 公网 IPv4。有可用公网 IPv6 时再加 AAAA。使用自动签发时允许 80/tcp 和 443/tcp 到达 VPS，另为选定的 VPN 协议放行对应端口。默认 Hysteria2 使用 8443/udp，可选 AnyTLS 使用 8443/tcp。使用前确认客户端支持所选协议。面板、数据库和 Redis 的内部端口不对外开放。 [网站与 DNS](WEB_ACCESS_SETUP.md) · [sing-box 协议](https://sing-box.sagernet.org/configuration/inbound/)

## 2. 拉取源码并启动向导

全新 VPS 执行 [README 的一键安装命令](../README.md#一键安装)，只需替换域名。快速入口使用当前检出的提交和默认同机配置。等待 HTTPS 启用后，打开 `https://你的域名/account?login=admin`，用终端显示的临时凭据登录并修改密码，然后跳到「创建用户并导入客户端」。

需要指定 NAT 公网地址、仅安装某个组件、使用源码压缩包或自定义设置时，从源码目录运行 `sudo bash ./install.sh vps`，按下节操作。公开仓库允许匿名通过 HTTPS 拉取。向导使用刚检出的完整提交号；使用源码压缩包时，会要求输入完整提交号。

域名尚未就绪时，可从完整仓库先运行 `sudo bash ./install.sh vps prepare`，选择部署模式，等待程序和镜像准备完毕。此阶段可在确认后安装缺少的宿主机依赖，面板数据库、管理员、网站和节点留到下一阶段启用。之后从同一源码目录和提交运行 `sudo bash ./install.sh vps`，选择同一模式并接着配置。仅节点模式不需要域名或面板管理员。

## 3. 完成安装向导

1. 选择 `all` 在同一台 VPS 安装面板和节点，直接回车即可。`panel` 只装面板，`node` 只装节点。
2. 按提示确认所需系统工具和数据库初始化。面板需要 Docker。全新且受支持的 Debian 或 Ubuntu 主机缺少 Docker 时，可输入 `INSTALL DOCKER` 确认安装。已有 Docker 由向导检查版本和 Compose。
3. 输入主域名。向导查询 A 和 AAAA，与本机网卡地址匹配。VPS 使用 NAT 时按提示输入云控制台列出的公网地址。自动签发无需邮箱。
4. 全新同机模式选择 VPN 协议，默认 Hysteria2，端口 8443，节点名「本机 VPN」。UDP 受限时可选择 AnyTLS，并放行 8443/tcp。已运行的独立 UFW 可以在确认后为网站和选定 VPN 添加入站规则，云安全组仍由你设置。
5. 选择在哪里设置管理员密码。按回车走终端流程，输入用户名及两次密码确认，密码不回显。输入 `y` 选择网站流程，终端会在私有会话中显示 `setup-admin` 和随机临时密码。等 HTTPS 启用后，到 `https://你的域名/account?login=admin` 登录并设置正式密码，再到 `https://你的域名/admin/` 用同一用户名和新密码登录。请保留当前管理员凭据用于续装验证。已在网页改密时使用新密码。

## 4. 创建用户并导入客户端

同机自动登记的新面板中，打开 **首次设置**，输入服务器终端显示的一次性代码。代码有效期一小时，用过后绑定当前管理员登录和来源 IP。从终端运行 `sudo bash /var/lib/vasmax2/current/install.sh vps setup-code` 可为尚未完成的设置重新签发。

节点确认后，在向导中创建首个使用者并使用「个人 VPN」策略。模板默认总流量 50 GiB、最多 3 台设备，可在用户管理里调整。到个人中心用新账号登录、改密、添加设备。节点确认设备凭证后，在订阅页选择客户端格式、复制链接或扫描二维码，再回管理端重新检查并完成首次设置。订阅是带访问凭证的连接配置，请只交给对应设备的使用者。独立面板使用原有用户和节点管理页面办理。

如果订阅仍在等待，打开管理后台的节点和设备详情，查看节点心跳、配置回执和账号授权。安装结束时的 systemd 状态仅代表进程已启动，客户端导入与转发要在目标环境核对。

单独轮换账号的代理凭证后，签名节点在确认新凭证前会暂时从账号订阅中移除。单独设备链接以对应设备的凭证回执为准。

个人中心的账户用量是账面已入账数据。检查实际可用额度时，还应看节点租约、尚未送达面板的记录和设备是否已确认。设备周期只有未确认写入时会单列上界。 [流量口径](FULL_PROJECT_REVIEW.md#最终-xray-路径矩阵)

## 5. 日常维护

先按[固定新版运维入口](../deploy/VPS.md#更新及日常操作)设置 `VPS_INSTALLER`，更新前指定目标提交 `TARGET_COMMIT`。回滚后仍用同一固定新版安装器。

```sh

sudo bash "$VPS_INSTALLER" vps status
sudo bash "$VPS_INSTALLER" vps logs
sudo bash "$VPS_INSTALLER" vps versions --github-https
sudo bash "$VPS_INSTALLER" vps backup
sudo bash "$VPS_INSTALLER" vps backup-list
sudo bash "$VPS_INSTALLER" vps update --github-https --commit "${TARGET_COMMIT:?请先指定目标版本}" --allow-panel-migrations
```

管理后台的 **VPS 运维** 显示最近检查、证书到期、队列、调度和最近封存的面板备份，可复制服务器命令。更新默认选择稳定标签，也可用 `--tag` 或 `--commit` 指定；有迁移变更时须单独审阅和确认。备份短暂停写，将应用数据、适用的节点账本和托管网站配置封存在 `/var/lib/vasmax2/backups/`。封存时独立保存清单摘要。`backup-check` 和 `restore` 均传入 `--manifest-sha256` 及该摘要。暂存后仍需在隔离环境核验并导入。代码回滚前核对旧版本对当前数据库和 WAL 的兼容性。 [备份、恢复和回滚](../deploy/VPS.md#备份恢复和回滚) · [低配设置](LOW_RESOURCE_VPS.md)
