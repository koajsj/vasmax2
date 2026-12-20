# VasmaX2 候选发布审查

本报告覆盖基线 `8f921cf11bed39a9ca142932e2534b4ac549d083` 之后的候选源码。部署前需要处理仍启用的历史凭据，并在隔离环境完成部署与数据恢复验收。分发历史资源前还需核对其授权。 [文件和 Git 状态](AUDIT_COVERAGE.md) · [体积和打包范围](REPOSITORY_SIZE_REPORT.md) · [上游及许可证](UPSTREAMS.md) · [VPS 验收](VPS_ACCEPTANCE.md)

## 安装与使用

| 环节 | 源码行为 | 用户需完成 |
| --- | --- | --- |
| 选部署模式 | `sudo bash ./install.sh vps` 推荐同机，支持仅节点、仅面板、同机。预检检查系统、架构、内存、CPU、磁盘、端口、已安装程序和服务。 | 准备受支持的 systemd Linux。面板需具备受支持的 Docker Engine 和 Compose，符合条件的全新主机可通过一键入口安装。 |
| 获取源码 | 支持单仓库 HTTPS 只读令牌或 SSH Deploy Key，稳定标签或完整提交锁定源码。系统工具在用户授权后从系统软件源安装。 | 公开仓库的一键安装使用 HTTPS 拉取，无需令牌。私有仓库选择只读凭据和目标版本。令牌若需组织审批，由仓库所有者完成。 |
| 配置网站 | 复用系统 Nginx 和 Compose。用 DNS 与本机地址核对 IPv4/IPv6，生成 HTTPS、同源 API 和站点配置，设置 ACME 续期。受保护的自备证书和外部反代仍有入口。 | 设置域名 DNS 和云安全组。NAT 环境提供云控制台的公网地址。完成公网浏览器核验。 |
| 启用 VPN | 全新托管同机默认 Hysteria2 8443/udp，可选 AnyTLS 8443/tcp。自动登记签名节点并建立「个人 VPN」访问策略，默认 50 GiB 和 3 台设备。经确认可添加独立 UFW 应用档案。 | 选择客户端支持的协议。确认 UFW 授权或自行在其他宿主机防火墙放行所需端口。 |
| 首次登录 | CLI 创建首位管理员。React 首次设置复用当前权限控制、建号表单和签名节点回执。Blade 用户中心完成初始改密、设备管理和订阅二维码。 | 一键安装后用终端显示的临时凭据到管理域名的 /account?login=admin 设置密码，再登录 /admin/。在私有终端领取独立的首次设置代码。创建使用者、用其账号登录、改密和添加设备。 |

首次设置代码为 32 字节随机数据，数据库保存 SHA-256，60 分钟失效。领取后绑定管理员、当前 Sanctum 令牌及来源 IP。写请求需要同源 JSON，并按管理员限速。审计只记录操作元数据。设备凭证应用、初始改密和签名策略就绪后可完成设置。终端可在完成前撤销旧代码并重新签发。仅新装同机自动登记的部署有待完成状态。 [操作步骤](PERSONAL_VPN_SETUP.md) · [生产网站](WEB_ACCESS_SETUP.md)

## 更新、备份和恢复

- `versions` 列出稳定标签。更新比对远端广告引用、拉取对象及解析后的提交，记录源文件、核心依赖补丁和工件的摘要。在候选目录准备后使用本地版本指针切换。源码摘要用于本地完整性校验，来源信任依赖核对仓库身份和经过审阅的固定提交。
- 候选提交没有稳定标签时，用 `--commit` 选定完整提交 SHA。有旧稳定标签的仓库默认仍选择最新稳定标签。
- `backup` 在托管停写窗口封存 MySQL、Redis、面板配置、密钥、适用的节点 WAL 和核心版本。托管 Nginx 站点、证书及续期文件纳入校验。外部节点、外置存储、外部代理和自定义路径仍需按同一时间点另行备份。备份含凭证，使用受控加密存储。
- `backup-list` 列出封存状态，`backup-check` 与 `restore` 使用 `--manifest-sha256` 核对独立摘要。未验证来源默认不能暂存。按[固定新版入口](../deploy/VPS.md#更新及日常操作)运维，暂存后仍需核对来源和数据。导入须在隔离环境先核对 MySQL 版本、迁移、核心、节点签名及 WAL 水位。代码回滚只能选择兼容且存在于本机的受控版本。升级越过迁移或新 WAL 写入边界后，恢复流程保留事务并要求确认兼容性。
- VPS 运维页显示最近采集的版本、证书期限、备份、队列和调度状态，提供真实服务器命令。网页的一键更新、创建备份及导入恢复仍未实现。宿主机操作依赖 root 权限，当前浏览器和面板容器只获得运维摘要读取权。证书续期后可通过 CLI 刷新摘要。 [命令和失败恢复](../deploy/VPS.md)

安装失败会显示阶段和退出码。准备阶段可修正依赖、权限或磁盘后重试。已有事务时按提示用 `recover`，首装已写入面板数据时按 `recover --resume-initialization` 继续，保留原管理员凭据。已有部署先核对迁移及 WAL。受控 UFW 档案可用 `firewall-status` 检查，经确认后用 `firewall-remove` 移除。

## 计量与配额

| 口径 | 当前证据 |
| --- | --- |
| `endpoint_confirmed` | Xray Freedom 普通直连 TCP／UDP 上行、Trojan 原生 TCP 下行及符合条件的 VLESS 原生 TCP 下行。短写采用本地 Writer 返回的前缀长度，VLESS 响应头从载荷中扣除。该口径覆盖本地写入接受量。 |
| `pipeline_accepted` | VMess、VLESS Vision 或额外加密、UDP 回程封装、Mux／XUDP、部分封装传输和定制出站的相关方向继续按交接边界计量。支持 Freedom 直连写入的上行仍按该上行证据计量。 |
| `uncertain` | 写入结果未持久化、底层只能报告失败等情况下保存可能写入上界，保守占用预算，面板把上界留在未确认维度。单核心每次崩溃的意向上限为 128 × 64 KiB，前提是存储兑现同步写入。 |
| `unknown` | 没有周期行时保留未知。目标归属未知可同时有实际转发字节。历史节点归属为 `legacy_unverified`，继续按旧协议和 ID 单列。 |

托管总额度与 UTC 日、月额度都以适配器结算的双向载荷计费。端点确认量是其中的子集，只扣一次。节点在写入前预留预算，未确认授权继续保留。流水批次与收据在同一事务提交，签名 ACK 后节点才推进本地水位。面板的账面余量仍可能高于节点扣除在途预留后的可用额度。 [数据路径与 F-06](FULL_PROJECT_REVIEW.md#最终-xray-路径矩阵) · [WAL 和授权](../flowcore/README.md)

## 低配取舍

- 节点限制工件准备并行度。Low 同机安装每 20 秒采集受控连接，签名租约和 WAL 计量保持原节奏。
- Low 使用 1 个 PHP Web Worker、1 个任务 Worker 和 1 个 Horizon Worker。MySQL 缓冲池 96 MiB、连接上限 32、TempTable 32 MiB。Standard 为 2/1 个 Octane Worker、分组 Horizon、128 MiB 缓冲池、64 个连接和 128 MiB TempTable。已有数据库容器在普通更新中不会重建。
- Redis 留在私网，保留 AOF 配置和 `noeviction`。托管站点可直接提供哈希静态资源，Blade 按需加载二维码模块。审计列表分页并限制查询时间和保留期。

这些是源码中的设置与执行路径。没有 VPS 内存、延迟或吞吐测量结果。 [资源档位](LOW_RESOURCE_VPS.md)

## 敏感信息、许可证与发布门槛

- 当前树没有旧密保卡截图及该图片引用。图片仍可从历史提交 `83228e863cb434a360ccfc0d0938ef759a8db839` 的 `panel/docs/images/verification-code-security-card.png` 检索，SHA-256 为 `ee801f462103ef09d0e1b03ba228e37157b357ec2bf25573f2bed6974e397a16`。如果部署仍用该卡，应把它视为已暴露并作废。用全权管理员进入「管理员密保卡」，输入当前密码并生成新卡，私下保存新卡，销毁旧副本。所有者还须检查管理员登录和密保卡操作记录，撤销可疑会话并轮换可能一同泄露的密码与密钥。线上卡状态未核实，Git 历史未改写。
- 当前树和本地可达 Git 历史扫描覆盖常见私钥块、GitHub／云访问令牌、Laravel 应用密钥和带密码的数据库 URL，没有匹配到成品凭据。图片风险来自内容审查，普通文本扫描无法识别卡片。扫描范围为本地可见数据。
- 托管模式使用 HTTPS、严格 Host 和实际 Docker 网桥网关，保持私网数据库和 Redis。管理员敏感接口由后端校验，Blade 表单使用会话和 CSRF。Web 密码变更撤销 Web 凭证，设备、代理 UUID 和订阅凭证按自身生命周期管理。节点密钥与证书留在宿主私有路径，GitHub helper 仅向项目的 HTTPS 仓库提交凭据。 [生产访问边界](WEB_ACCESS_SETUP.md)
- 账号、访问策略、设备订阅和公告是当前面向使用者的功能。商业交易入口、Vue 用户端、工单和知识库仍处于退役状态。历史数据和兼容迁移保留。Alpine CSP 继续使用锁定的 `@vue/reactivity` 与 `@vue/shared`。 [非商业化范围](NON_COMMERCIAL_ARCHITECTURE.md) · [前端依赖边界](FRONTEND_ARCHITECTURE.md)
- 项目和上游许可证保持原样。历史主题图标及字体的上游分发件授权仍有待核对项。发布前应按实际打包清单核查。 [许可证清单](../LICENSES.md)

## 验证范围

本轮复核相关前端、Laravel、数据表、签名节点、流水回执、托管核心及更新恢复调用链。静态检查涵盖 PHP、Shell、JavaScript、JSON/YAML、Go 格式、TypeScript 无输出类型检查、离线双架构依赖图、四份补丁适用性、Markdown 文件链接和 Git Diff。逐文件台账沿用有证据的前轮审查，并更新本轮文件。 [静态检查和覆盖统计](AUDIT_COVERAGE.md)

候选源码审查未执行测试、构建、服务启动、迁移、VPS 操作、部署、浏览器验收、真实 VPN 连接、故障恢复演练或性能测量。版本标签、部署镜像和 Release 工件不在本次源码交付范围。


## 候选制品核对

节点、两套核心和面板的手动工作流输出相同提交、对应架构的候选制品，以及 SPDX JSON、`candidate-provenance.txt` 和 `candidate-sha256.txt`。构建前和生成清单时都核对检出的提交，并拒绝修改过的文件、未跟踪文件和忽略文件进入候选工作区。产品版本取自 `VERSION`。来源清单记录完整提交、核心锁、功能和依赖补丁、对应锁文件和工作流运行编号。在可信私有工作流下载后，先核对运行编号及源码提交，再按 `sha256sum -c --strict candidate-sha256.txt` 校验制品。核心另核对各自原有 provenance 和源码包。制品摘要绑定文件内容，签名证明需要独立可信来源。私有仓库的 GitHub 托管证明依赖 Enterprise Cloud 权限。 [GitHub 制品证明](https://docs.github.com/en/actions/how-tos/secure-your-work/use-artifact-attestations/use-artifact-attestations)

PR 与 `main` 触发只读静态检查，范围包括语法、格式、TypeScript 无输出类型检查和 Composer 锁一致性。候选构建由维护者手动触发。公开仓库执行三个候选构建前需要勾选 confirm_public_artifacts，确认构建日志、制品和 SBOM 可以公开。候选制品保留 7 天，需要保密时使用受限的私有仓库。正式 Release 由维护者审核和发布。发布验证工作流一次取得两个架构的 `VasmaX_linux_*` 原始节点二进制及其 `.sha256`，以及受控核心、源码归档和 provenance。它检查标签对应的源码提交、Go 版本、架构和制品摘要。候选 SBOM 及构建证明由维护者在发布前另行核对。GoReleaser 归档和私有 Actions 制品下载链接无此安装契约。私人部署优先使用已审阅的完整源码提交及只读凭据，旧独立安装命令只在确有匹配的 Release 附件或已核对的本地原始制品时可用。 [源码安装](../deploy/VPS.md)


建议在 GitHub 当前计划支持的情况下为 `main` 启用分支保护或 Ruleset。先确认新静态工作流正常产生两个检查，再将 `syntax` 和 `panel-dependencies` 设为由 GitHub Actions 报告的必需检查。禁止强推和删除主分支，并保留团队实际能完成的 PR 审查要求。 [GitHub 分支保护](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-protected-branches/about-protected-branches)
