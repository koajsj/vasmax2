# 上游与导入记录

2026-12-05 对照锁定上游快照复核 Xray 的 pipe、Freedom、首次响应和 Mux 写入。功能补丁覆盖 Freedom 直连上行与使用原生 TCP 写入的 Trojan 和部分 VLESS 下行。两套核心的上游提交和依赖补丁保持原版本。 [源代码证据](FULL_PROJECT_REVIEW.md#xray-端点计量) · [补丁摘要](CAPABILITIES.md#核心一致性清单)

| 组件 | 源仓库 | 本地基线 |
| --- | --- | --- |
| VasmaX | [koajsj/vasmax](https://github.com/koajsj/vasmax) | `165a78596b8dca6af31b857d6af837b55aca5561` |
| Xboard-Plus | [jungann2/Xboard-Plus](https://github.com/jungann2/Xboard-Plus) | `6856dd7354142a46150c6071f27291ca46a0d8c1` |
| 旧管理后台资源 | [cedar2025/xboard-admin-dist](https://github.com/cedar2025/xboard-admin-dist) | 原引用 `51829731245de0b4b90f4fd9813b8d1a9b1ac4b8`，已从交付树移除 |

导入基线是上述 HEAD 对应的两个本地现有工作区。第一、二轮未提交的源码、文档、权限加固以及被有意移除的测试都属于这个基线。为避免将已删除测试、历史运行数据或历史凭证带入同一仓库，导入使用当前源码快照。历史查阅沿用原仓库。

源码部署使用选定 Git 提交、产品版本、两套核心版本锁和本地 SHA256 清单。核心标签和提交不匹配或补丁无法应用时停止。托管构建与首次安装使用固定 OCI 索引摘要的 Node、Swoole、PHP 扩展安装工具、MySQL 和 Redis。本次核对索引原文摘要和 Linux 双架构。系统包、扩展及自管样例的镜像需要另行核对。 [镜像配方](../panel/Dockerfile) · [托管 Compose](../deploy/panel.compose.yaml)

## 旧管理端恢复记录

原提交不在本地对象库或 pack 中。上游和 34 个公开 fork 的精确提交查询未找到对象，上游归档返回 HTTP 404。面板 Release 没有附件，公开构建记录没有相应产物。 [原提交查询](https://github.com/cedar2025/xboard-admin-dist/commit/51829731245de0b4b90f4fd9813b8d1a9b1ac4b8) · [Xboard-Plus 发布记录](https://github.com/jungann2/Xboard-Plus/releases)

同日期构建 `cbad22a3cd4ae247866a264dcd72aa93c0de1e62` 由上游面板实际引用，标注源码短提交 `cb9f68c5`。主 JS 的 SHA256 是 `e98cf0d5d490c6e14094a5b32f5501b5b4023c3b59e9cff079b460901801f39e`。静态核对确认其调用用户、节点、订单、支付、配置及插件 V2 API，并包含英语、简体中文和俄语资源。它缺少 Xboard-Plus 专有密保卡与节点分享解析界面。公开 `main` 的 `ef5f43da335092cbff8fdf0ad7ff9b4d92d7d0d7` 标注源码短提交 `a260c84d`，主 JS 的 SHA256 是 `f04f09a95bfdb04fa5132e336bf87c364d4e360cb95774872ff18eb69e9bcd77`。两份构建都含有 DOMPurify 3.2.7，发布树无许可证，公开面板源码仓库也未找到这两个前端源码提交。 [同日期构建](https://github.com/cedar2025/xboard-admin-dist/commit/cbad22a3cd4ae247866a264dcd72aa93c0de1e62) · [公开 main 构建](https://github.com/cedar2025/xboard-admin-dist/commit/ef5f43da335092cbff8fdf0ad7ff9b4d92d7d0d7) · [DOMPurify 安全公告](https://github.com/advisories/GHSA-v2wj-7wpq-c8vv)

原面板历史中仍有改为子模块前的发布文件，包含同版本 DOMPurify。当前面板默认路由进入 React 管理端或 Blade 用户中心，历史管理产物退出产品页面入口。旧 v2board 用户主题的应用包、绑定样式和语言模块也已退出，主题图标及以往构建出处仍保留。历史构建及其公告用于上游溯源。 [非商业化架构](NON_COMMERCIAL_ARCHITECTURE.md)

Go、PHP、JavaScript 依赖分别由 `go.sum`、`panel/composer.lock` 和 `panel/package-lock.json` 记录。VPS 引导工具链至少 Go 1.21，节点构建固定 `go.mod` 的 1.26.11。一键安装临时引导归档在 `deploy/go-bootstrap.sha256` 中固定 Linux amd64 和 arm64 的官方下载摘要，更新节点 Go 版本时同步更新这两项。Xray 和 sing-box 专用工具链分别由核心锁固定为 1.27.4 和 1.26.11。制品记录构建实际使用的版本。 [Go 维护版本](https://go.dev/doc/devel/release)

### Go 依赖校验

根模块通过 `replace vasmax/flowcore => ./flowcore` 使用同一提交内的源码。[go.work](../go.work) 将两者明确列为本地模块。根目录执行以下命令，先核对独立构建实际使用的路径，再校验已下载的外部模块。

```bash
test "$(GOWORK=off go list -mod=readonly -m -f '{{.Dir}}' vasmax/flowcore)" = "$PWD/flowcore"
GOWORK="$PWD/go.work" go mod verify
```

Go 1.27.1 在 `GOWORK=off` 下单独校验根模块时，仍会为本地 `vasmax/flowcore` 寻找不存在的 ziphash。不要为本地源码伪造摘要。CI 的双架构 vet、节点和核心构建使用独立模块。核心准备脚本复制本地 FlowCore 到隔离目录。发布时还要核对提交、补丁和 `flowcore_source_sha256`，缓存校验无法证明本地源码来源。

### 面板运行时

托管面板的基础镜像固定为 PHP 8.4.28／Swoole 6.3 的双架构索引。PHP 8.4 安全维护至 2028 年底。原 Composer 锁继续声明 PHP 8.2 作为解析平台，离线核对该锁允许 8.4.28，未来工件构建检查镜像内扩展及实际 PHP 平台要求。Laravel 仍为 12。现有 Octane 2.11、Tinker 和开发用 Debugbar 限制 Laravel 13，现有缓存不足以得到新版完整依赖解，本轮保留现有依赖。Laravel 13 后续须核对会话、队列、缓存序列化、插件和渲染/API 契约。 [PHP 支持期](https://www.php.net/supported-versions.php) · [Swoole 镜像](https://hub.docker.com/r/phpswoole/swoole) · [Laravel 13 升级说明](https://laravel.com/php/docs/13.x/upgrade)

核心版本和授权由 [cores/versions.tsv](../cores/versions.tsv) 固定。每个核心另有依赖安全补丁，固定 Go 模块版本及校验和。制品溯源文件同时记录功能补丁与依赖补丁的 SHA256。更新核心时，复核认证、路由、计量和关闭调用点，检查两类补丁在完整固定源码上的适用性，并同步核心工件来源与声明。

以下为前期已有快照时的审查记录，本轮未重新应用核心补丁。前期用保留的锁定上游源码核对 SOCKS 空列表认证、Xray 缺省监听地址和 sing-box 传输及 DNS 解析契约。两套功能补丁和依赖补丁通过适用性检查。本轮版本、依赖范围和静态安全查询数量见 [覆盖报告](AUDIT_COVERAGE.md)。

Xray XUDP 关闭路径保留 `GlobalID`，以匹配锁定上游的会话关闭引用。本地补丁摘要已更新，任何此前构建的工件仍属于其原修订。两份依赖补丁核对了变更的模块声明与校验行。Go 公告按当前 Linux 发布入口的包图与更宽的已查询依赖范围分别记录。 [补丁摘要](CAPABILITIES.md#核心一致性清单)

GitHub Actions 将外部步骤固定到官方提交。面板审阅构建分别使用原生 amd64、arm64 runner。OCI 已固定索引，镜像内包、打包结果与实际运行架构仍需核验。 [工作流](../.github/workflows/manual-panel-build.yml)

本次在 Xray 固定上游的 Blackhole 中停止读取受托管的 UDP 丢弃载荷。更新后的功能补丁与既有依赖补丁分别校验。仅凭核心版本号无法区分同一个上游提交上的不同 VasmaX2 构建，应核对制品的补丁摘要。 [核心一致性](CAPABILITIES.md#核心一致性清单)

候选版移除了 Stripe SDK 和已无使用方的 PHP Curl 包，其余 Composer 锁定版本不变。前期复查过锁文件及四份核心补丁的适用性。Alpine CSP 使用 `@vue/reactivity` 作为响应式实现，产品依赖没有 Vue 页面运行时。
