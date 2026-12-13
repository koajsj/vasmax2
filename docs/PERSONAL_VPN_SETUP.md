# 在一台 VPS 上安装个人 VPN

管理端区分带签名身份的当前节点流量与原协议 ID 的历史统计。选择不同核心时对照其计量边界。 [能力矩阵](CAPABILITIES.md#核心与协议)

## 1. 准备 VPS 和域名

使用带 systemd 的 Linux VPS。同机模式需要 Docker Engine 28.3.3 或更新的受维护正式版、Docker Compose 插件，以及 Go 1.21 或更新的正式版引导工具链。准备新节点工件时，向导可在确认后通过系统软件源安装缺少的 Go。源内版本过低时需使用可信来源安装满足要求的版本。Docker 与 Compose 由部署者维护。 [VPS 安装与维护](../deploy/VPS.md#初次准备) · [Go 工具链](https://go.dev/doc/toolchain)

把域名的 A 记录设为 VPS 公网 IPv4。有可用公网 IPv6 时再加 AAAA。使用自动签发时允许 80/tcp 和 443/tcp 到达 VPS，另为选定的 VPN 协议放行对应端口。默认 Hysteria2 使用 8443/udp，可选 AnyTLS 使用 8443/tcp。使用前确认客户端支持所选协议。面板、数据库和 Redis 的内部端口不对外开放。 [网站与 DNS](WEB_ACCESS_SETUP.md) · [sing-box 协议](https://sing-box.sagernet.org/configuration/inbound/)

## 2. 给 VPS 开通私有仓库的只读访问

进入 GitHub **Settings → Developer settings → Personal access tokens → Fine-grained tokens**，选定有效期和 `koajsj/vasmax2` 仓库，授予 **Contents → Read-only**。在 GitHub 打开已审阅的提交并下载源码 ZIP，把它传到 VPS 的私有目录并解压。没有稳定标签时，记下提交页的完整 SHA。 [创建细粒度访问令牌](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens#creating-a-fine-grained-personal-access-token)

在解压目录执行下面的命令，粘贴令牌时终端会隐藏输入。安装器先检查仓库的 `main` 可读取，再用 root 私有文件保存凭据。更新同样读取该文件。已有只读 SSH Deploy Key 的部署可跳过该命令，确保 root 可用该密钥并核对 GitHub 主机公钥。 [GitHub Deploy Key](https://docs.github.com/en/authentication/connecting-to-github-with-ssh/managing-deploy-keys) · [GitHub 主机公钥指纹](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/githubs-ssh-key-fingerprints)

```sh
sudo bash ./install.sh vps github-auth
sudo bash ./install.sh vps
```

向导优先选择稳定标签。缺少稳定标签时，有 Git 元数据的检出目录可确认当前完整提交。使用 ZIP 时，先把 `TARGET_COMMIT` 设为记录的完整提交，再执行 `sudo bash ./install.sh vps install --mode all --commit "$TARGET_COMMIT" --allow-panel-migrations`。同意由系统软件源补装缺失工具时加 `--install-deps`。安装器只从远端取得已关联的源码修订。

## 3. 完成安装向导

1. 选择 `all` 在同一台 VPS 安装面板和节点。`panel` 只装面板，`node` 只装节点。
2. 输入主域名。向导查询 A 和 AAAA，与本机网卡地址匹配。VPS 使用 NAT 等情况需要手动输入云控制台列出的公网地址。自动签发无需邮箱。
3. 全新同机模式选择 VPN 协议，默认 Hysteria2，端口 8443，节点名「本机 VPN」。已有节点或 `external` 外部反代沿用自己的配置。UDP 受限时可选择 AnyTLS。
4. 确认建立托管数据库表和首位管理员，输入管理员用户名、强密码和确认密码。向导可在授权后安装系统工具，检查冲突和磁盘。已运行的独立 UFW 可以在确认后为网站和选定 VPN 添加入站规则，云安全组仍由你设置。
5. 浏览器打开 `https://你的域名/admin/` 登录。用户访问 `https://你的域名/`。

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
sudo bash "$VPS_INSTALLER" vps versions
sudo bash "$VPS_INSTALLER" vps backup
sudo bash "$VPS_INSTALLER" vps backup-list
sudo bash "$VPS_INSTALLER" vps update --commit "${TARGET_COMMIT:?请先指定目标版本}" --allow-panel-migrations
```

管理后台的 **VPS 运维** 显示最近检查、证书到期、队列、调度和最近封存的面板备份，可复制服务器命令。更新默认选择稳定标签，也可用 `--tag` 或 `--commit` 指定；有迁移变更时须单独审阅和确认。备份短暂停写，将应用数据、适用的节点账本和托管网站配置封存在 `/var/lib/vasmax2/backups/`。封存时独立保存清单摘要。`backup-check` 和 `restore` 均传入 `--manifest-sha256` 及该摘要。暂存后仍需在隔离环境核验并导入。代码回滚前核对旧版本对当前数据库和 WAL 的兼容性。 [备份、恢复和回滚](../deploy/VPS.md#备份恢复和回滚) · [低配设置](LOW_RESOURCE_VPS.md)
