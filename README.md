# VasmaX2

VasmaX2 是供少量成员自托管的非商业个人 VPN。VasmaX Linux 节点和 Xboard-Plus 面板位于同一个仓库。Laravel 管理账号、设备、订阅和节点策略。Go 节点同步凭证并转交策略。受控代理核心执行精确断连、限速、配额和连接级计量。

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

用户从网站首页登录、修改 Web 密码、管理设备、查看流量，以及复制或扫描订阅链接。新普通账号可仅使用用户名，原有邮箱账号继续兼容。公开注册入口拒绝请求。Web 登录密码、代理凭证与订阅令牌分别管理。

## 数据来源

本地审计修订的源码范围、修复和待验收项见 [静态审计报告](AUDIT.md)。更新既有严格托管部署时，先升级面板并应用租约回执迁移，等待节点重新确认租约，再核对订阅和节点状态。

托管 Xray 的 VLESS、VMess、Trojan 和托管 sing-box 的 Hysteria2、TUIC、AnyTLS、SOCKS、Naive 走受控代理路径。支持设备身份证明的协议由面板单独标记。注册设备、已观测在线设备与连接、未覆盖节点分开显示。托管流量按各核心适配器的写入结果计量。Xray 已确认的端点写入按方向单列，其他路径仍使用管道口径。可确认归属目标的域名计入相应域名，其余归入 UNKNOWN。域名审计不读取 HTTPS 内容。 [流量控制协议](flowcore/README.md) · [面板流量台账](panel/docs/vasmax-flow-journal.md)

## 安装和维护

从已审阅的源码运行 `sudo bash ./install.sh vps`。同机模式可用已解析的域名配置 Nginx 和 HTTPS，自动登记 Hysteria2 或 AnyTLS 节点并创建个人访问策略。首次登录管理端后，用服务器终端发放的一次性代码进入设置向导。源码部署也支持独立节点和独立面板。首位管理员和普通用户均可用用户名，无需提供邮箱。 [个人 VPN 安装](docs/PERSONAL_VPN_SETUP.md) · [网站地址与 HTTPS](docs/WEB_ACCESS_SETUP.md)

私有仓库可用仅限此仓库的 GitHub 只读令牌或 Deploy Key。管理端显示最近核验的运维状态，系统更新、备份和恢复通过服务器终端办理。 [VPS 安装与维护](deploy/VPS.md) · [低配 VPS 配置](docs/LOW_RESOURCE_VPS.md) · [候选发布说明](docs/RELEASE_CANDIDATE.md)

逐文件盘点和静态检查见 [审查覆盖报告](docs/AUDIT_COVERAGE.md)，部署打包范围和体积见 [仓库体积报告](docs/REPOSITORY_SIZE_REPORT.md)。独立节点升级后要重新生成已有运行配置和 Nginx 片段，再核对回环监听与订阅读取权限。严格托管节点使用签名账本。

节点工件与项目提交、上游版本、工具链、FlowCore 协议及补丁摘要绑定。恢复点记录 MySQL 版本、已应用迁移和可用的 WAL 水位。正式使用前在隔离环境按 [VPS 运行验收手册](docs/VPS_ACCEPTANCE.md) 完成安装、升级和数据恢复演练。

使用 [部署说明](deploy/README.md) 安装面板及 Linux 节点。面板从本地 `panel/` 上下文打包，PHP 与前端依赖分别锁定在 `composer.lock` 和 `package-lock.json`。Web 容器使用非 root 用户，数据库与 Redis 通过私网连接。节点继续由 systemd 管理。受控模式每个逻辑节点使用一个已锁定的核心。已有站点先升级面板再升级节点。启用严格模式前完成旧凭证和流量台账交接。生产账户、管理和订阅入口要求 HTTPS，并由面板信任明确配置的反代地址。

[VERSION](VERSION) 标识产品版本，现有节点 `--version` 接口保持可用，面板另记录源码修订，Web 资源由同一修订的 Vite manifest 标识。仓库工作流默认等待手动触发。二进制、镜像和 Release 需单独授权生成与发布。

[组件许可证](LICENSES.md) · [上游与依赖记录](docs/UPSTREAMS.md) · [原面板文档](panel/README.md) · [前两轮交付记录](panel/docs/vasmax/delivery.md)
