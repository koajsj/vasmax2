# 上游与导入记录

| 组件 | 源仓库 | 本地基线 |
| --- | --- | --- |
| VasmaX | [koajsj/vasmax](https://github.com/koajsj/vasmax) | `165a78596b8dca6af31b857d6af837b55aca5561` |
| Xboard-Plus | [jungann2/Xboard-Plus](https://github.com/jungann2/Xboard-Plus) | `6856dd7354142a46150c6071f27291ca46a0d8c1` |
| 旧管理后台资源 | [cedar2025/xboard-admin-dist](https://github.com/cedar2025/xboard-admin-dist) | 原引用 `51829731245de0b4b90f4fd9813b8d1a9b1ac4b8`，已从交付树移除 |

导入基线是上述 HEAD 对应的两个本地现有工作区。第一、二轮未提交的源码、文档、权限加固以及被有意移除的测试都属于这个基线。为避免将已删除测试、历史运行数据或历史凭证带入同一仓库，导入使用当前源码快照。历史查阅沿用原仓库。

源码部署使用选定 Git 提交、产品版本、两套核心版本锁和本地 SHA256 清单。内核标签和提交不匹配或补丁无法应用时停止。仓库锁覆盖项目依赖；Docker 基础镜像和 MySQL、Redis 运行镜像标签在部署时另行核对摘要及安全更新。

## 旧管理端恢复记录

原提交不在本地对象库或 pack 中。上游和 34 个公开 fork 的精确提交查询未找到对象，上游归档返回 HTTP 404。面板 Release 没有附件，公开构建记录没有相应产物。 [原提交查询](https://github.com/cedar2025/xboard-admin-dist/commit/51829731245de0b4b90f4fd9813b8d1a9b1ac4b8) · [Xboard-Plus 发布记录](https://github.com/jungann2/Xboard-Plus/releases)

同日期构建 `cbad22a3cd4ae247866a264dcd72aa93c0de1e62` 由上游面板实际引用，标注源码短提交 `cb9f68c5`。主 JS 的 SHA256 是 `e98cf0d5d490c6e14094a5b32f5501b5b4023c3b59e9cff079b460901801f39e`。静态核对确认其调用用户、节点、订单、支付、配置及插件 V2 API，并包含英语、简体中文和俄语资源。它缺少 Xboard-Plus 专有密保卡与节点分享解析界面。公开 `main` 的 `ef5f43da335092cbff8fdf0ad7ff9b4d92d7d0d7` 标注源码短提交 `a260c84d`，主 JS 的 SHA256 是 `f04f09a95bfdb04fa5132e336bf87c364d4e360cb95774872ff18eb69e9bcd77`。两份构建都含有 DOMPurify 3.2.7，发布树无许可证，公开面板源码仓库也未找到这两个前端源码提交。 [同日期构建](https://github.com/cedar2025/xboard-admin-dist/commit/cbad22a3cd4ae247866a264dcd72aa93c0de1e62) · [公开 main 构建](https://github.com/cedar2025/xboard-admin-dist/commit/ef5f43da335092cbff8fdf0ad7ff9b4d92d7d0d7) · [DOMPurify 安全公告](https://github.com/advisories/GHSA-v2wj-7wpq-c8vv)

原面板历史中仍有改为子模块前的发布文件。该快照早于后续的插件、登录和密保卡变更，且包含同版本 DOMPurify。当前交付树没有替代发布包或子模块。旧管理 API 和可选入口继续保留，React 管理中心自带独立登录和密保卡、节点分享解析页面。套餐、订单、支付、插件和主要系统设置以现有 React 源码替代。历史管理发布包接入仍需要独立授权和版本核验。DOMPurify 公告影响 3.1.3–3.3.1 及 2.5.3–2.5.8，分别由 3.3.2 和 2.5.9 修复。 [旧资源接入方式](../deploy/README.md#历史资源接入)

Go、PHP、JavaScript 依赖分别由 `go.sum`、`panel/composer.lock` 和 `panel/package-lock.json` 记录。节点最低工具链为 Go 1.26.11。专用核心脚本和手动工作流从同一版本锁读取并核对精确补丁版本，制品记录实际工具链。升级时核对标准库安全公告和两种架构的包依赖图。PHP 锁文件以 PHP 8.2 为最低兼容平台。[Go 维护版本](https://go.dev/doc/devel/release)

核心版本和授权由 [cores/versions.tsv](../cores/versions.tsv) 固定。每个核心另有依赖安全补丁，固定 Go 模块版本及校验和。制品溯源文件同时记录功能补丁与依赖补丁的 SHA256。更新核心时，复核认证、路由、计量和关闭调用点，检查两类补丁在完整固定源码上的适用性，并同步核心工件来源与声明。

本次用保留的锁定上游源码核对 SOCKS 空列表认证、Xray 缺省监听地址和 sing-box 传输及 DNS 解析契约。两套功能补丁和依赖补丁通过适用性检查。本轮版本、依赖范围和静态安全查询数量见 [覆盖报告](AUDIT_COVERAGE.md)。

GitHub Actions 将外部步骤固定到原有主版本标签当前指向的官方提交。面板审阅构建分别使用原生 amd64、arm64 runner。OCI 基础镜像及其包仍随实际部署核验。 [工作流](../.github/workflows/manual-panel-build.yml)
