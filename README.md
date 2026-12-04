# VasmaX2

VasmaX2 将 VasmaX Linux 节点和 Xboard-Plus 面板放在同一个仓库。Laravel 管理账号、设备、订阅和节点策略。Go 节点同步凭证并转交策略。受控代理核心执行精确断连、限速、配额和连接级计量。

| 路径 | 内容 |
| --- | --- |
| `cmd/`、`internal/`、`pkg/` | VasmaX Go 节点、协议、同步与 systemd 安装 |
| `panel/` | Laravel 后端、React/TypeScript/Shadcn 管理中心、Vue/TypeScript/Naive UI 个人中心 |
| `flowcore/`、`cores/` | 代理流控制、预写日志、核心版本锁和补丁 |
| `deploy/`、`scripts/`、`.github/workflows/` | 部署说明、核心制品脚本及手动构建工作流 |
| `docs/`、`panel/docs/` | 迁移来源、节点说明、原面板文档及前两轮交付记录 |

## Web 管理中心和个人中心

管理员从 `/{secure_path}/vasmax` 创建账号、设置或生成初始密码、重置用户密码、管理设备及其凭证、分配协议和节点、设置配额和速率，以及查询在线连接、域名统计和节点回执。单连接、设备和账号断连分别验证归属和范围。需要禁止重连时，封禁或停用账号，或撤销设备凭证。离线、部分执行、过期和无回执都有独立状态。

React 管理中心接入套餐、订单、支付、插件、管理员委派角色和系统配置。原管理路径默认进入 React 中心，已有授权且通过清单校验的兼容资源可以并行接入。 [旧管理端恢复记录](docs/UPSTREAMS.md) · [统一能力矩阵](docs/CAPABILITIES.md)

用户从 `/account` 登录、修改 Web 密码、管理设备、查看流量，以及复制或扫描订阅链接。新普通账号可仅使用用户名，原有邮箱账号继续兼容。公开注册入口拒绝请求。Web 登录密码、代理凭证与订阅令牌分别管理。

## 数据来源

本地审计修订的源码范围、修复和待验收项见 [静态审计报告](AUDIT.md)。更新既有严格托管部署时，先升级面板并应用租约回执迁移，等待节点重新确认租约，再核对订阅和节点状态。

托管 Xray 的 VLESS、VMess、Trojan 和托管 sing-box 的 Hysteria2、TUIC、AnyTLS、SOCKS、Naive 走受控代理路径。支持设备身份证明的协议由面板单独标记。注册设备、已观测在线设备与连接、未覆盖节点分开显示。连接计量记录代理转发写入端实际接受的字节。可确认归属目标的域名计入相应域名，其余归入 UNKNOWN。域名审计不读取 HTTPS 内容。 [流量控制协议](flowcore/README.md) · [面板流量台账](panel/docs/vasmax-flow-journal.md)

## 安装和维护

源码部署入口为 `install.sh vps`，支持节点、面板和同机模式，从经核对的 Git 提交准备组件并保留回滚与恢复记录。使用 [Linux VPS 源码安装与维护](deploy/VPS.md) 查看私有仓库认证、HTTPS、备份和首次配置步骤。全项目静态记录见 [全项目审查](docs/FULL_PROJECT_REVIEW.md)。

逐文件盘点、覆盖进度和实际执行的静态检查见 [审查覆盖报告](docs/AUDIT_COVERAGE.md)。独立节点升级后要重新生成已有运行配置和 Nginx 片段，再核对回环监听与订阅读取权限。严格托管节点使用签名账本。

节点工件与项目提交、上游版本、工具链、FlowCore 协议及补丁摘要绑定。恢复点记录 MySQL 版本、已应用迁移和可用的 WAL 水位。正式使用前在隔离环境按 [VPS 运行验收手册](docs/VPS_ACCEPTANCE.md) 完成安装、升级和数据恢复演练。

使用 [部署说明](deploy/README.md) 安装面板及 Linux 节点。面板从本地 `panel/` 上下文打包，PHP 与前端依赖分别锁定在 `composer.lock` 和 `package-lock.json`。Web 容器使用非 root 用户，数据库与 Redis 通过私网连接。节点继续由 systemd 管理。受控模式每个逻辑节点使用一个已锁定的核心。已有站点先升级面板再升级节点。启用严格模式前完成旧凭证和流量台账交接。生产账户、管理和订阅入口要求 HTTPS，并由面板信任明确配置的反代地址。

[VERSION](VERSION) 标识产品版本，现有节点 `--version` 接口保持可用，面板另记录源码修订，Web 资源由同一修订的 Vite manifest 标识。仓库工作流默认等待手动触发。二进制、镜像和 Release 需单独授权生成与发布。

[组件许可证](LICENSES.md) · [上游与依赖记录](docs/UPSTREAMS.md) · [原面板文档](panel/README.md) · [前两轮交付记录](panel/docs/vasmax/delivery.md)
