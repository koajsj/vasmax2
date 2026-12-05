# VasmaX2 仓库与部署体积报告

测量于 2026-12-05。基线为 candidate 的 `main` 工作区，HEAD 为 `8f921cf11bed39a9ca142932e2534b4ac549d083`。优化前未暂存。历史约 141 MB 的数值没有对应本次测量快照。

## 实测对比

源码和 Docker 上下文使用常规文件长度。磁盘占用使用 `du -sk`，单位为 KiB。两列的优化后数据采集于写入本报告及发布暂存之前。提交、索引及本报告会小幅改变后续文件数和占用。

| 口径 | 优化前 | 优化后 | 变化 |
| --- | ---: | ---: | ---: |
| 完整 candidate 磁盘占用 | 24,408 KiB | 18,892 KiB | 减少 5,516 KiB（22.60%） |
| `.git` 磁盘占用 | 12,592 KiB | 7,084 KiB | 减少 5,508 KiB（43.74%） |
| 工作树磁盘占用，扣除 `.git` | 11,816 KiB | 11,808 KiB | 减少 8 KiB |
| 当前项目常规文件（含文档） | 10,367,575 B（697 个） | 10,364,117 B（696 个） | 减少 3,458 B |
| 前端源文件、Blade 视图、构建清单和兼容资源 | 4,875,459 B | 4,875,459 B | 0 B |
| 仓库内第三方兼容资源、锁文件和核心依赖补丁 | 4,877,153 B | 4,877,153 B | 0 B |
| 托管 VPS 源码快照的常规文件有效载荷 | 10,367,575 B | 10,364,117 B | 减少 3,458 B |
| 面板 Docker 构建上下文的项目文件 | 8,720,760 B（496 个） | 6,628,602 B（470 个） | 减少 2,092,158 B（23.99%） |

前端与第三方两行共有旧主题资源。Docker 上下文按当前源码和 [排除规则](../panel/.dockerignore) 静态盘点，包含构建入口及规则文件，未计传输协议与 tar 开销。部署快照采用 Git 树打包，保留离线文档。依赖目录、生产 Vite 资产、Go 和核心二进制、OCI 镜像层以及宿主机数据，由目标部署生成或获取，本轮未构建并测量这些工件。

### 最大目录

| 目录 | 优化前 KiB | 优化后 KiB |
| --- | ---: | ---: |
| `.git` | 12,592 | 7,084 |
| `.git/objects` | 12,404 | 6,892 |
| `panel/` | 9,788 | 9,780 |
| `panel/theme/` | 4,332 | 4,332 |
| `panel/docs/` | 2,080 | 2,080 |
| `panel/app/` | 1,608 | 1,608 |
| `internal/` | 1,024 | 1,024 |
| `panel/frontend/` | 372 | 372 |
| `docs/` | 312 | 312 |
| `panel/database/` | 304 | 304 |
| `panel/resources/` | 292 | 292 |
| `deploy/` | 204 | 204 |

## 清理和资源保留

- 删除失去插件入口和清单的支付宝适配器辅助类，共 1 个文件、4,634 B。现有支付回调仍返回 HTTP 410，历史表和迁移继续保留。
- 面板 Docker 上下文排除 `panel/docs/` 和 `panel/README.md`，避免将文档和截图复制至运行镜像。添加云存储密钥及嵌套环境文件排除，保留 `.env.example`。工作树和 VPS 离线源码保留文档。
- 仓库里未发现 `vendor`、`node_modules`、预构建 `public/build`、临时结果或被忽略的本地文件。未调整 Git 忽略规则。Docker 构建保留 React、Blade 模板、Alpine CSP、Tailwind、二维码、包清单和静态资产复制路径。
- 相同内容的旧客户端图标有两组，合计 11,093 B 的重复文件长度。主题按目录动态发布静态资源，文件名也可能被兼容客户端直接访问，本轮保留原路径。旧字体和 CSS 同样保留，部分素材授权仍需核对。 [组件许可证](../LICENSES.md)
- 历史截图由上游文档引用，保留在源码。未重新压缩图片或替换字体，未增删或升级依赖。保留两套核心补丁、FlowCore、版本锁、校验、部署脚本及许可证。

## Git 当前树与历史

基线提交有 728 个文件、15,541,674 B 常规文件有效载荷；候选工作区约 10.36 MB，主要差异来自此前已完成的旧主题应用包、商业入口和 Vue 页面清理。以上表格的优化前列是本轮的实际工作区，和基线提交的内容口径不同。

使用 `git repack -adk --no-write-bitmap-index` 把 1,403 个松散对象压进 1 个 pack。对象 ID 列表、三个原有提交的历史、引用与工作区状态比较一致。优化前的松散对象占 12,404 KiB；优化后的 pack 与索引占 6,878 KiB。仓库没有执行对象历史清除、过期清理或重写。GitHub 的历史对象占用未测量，本地打包不会主动重写远端历史。

### 可达历史中最大的 10 个 blob

| 字节 | 路径 | 当前树 |
| ---: | --- | --- |
| 1,414,378 | `panel/theme/Xboard/assets/umi.js` | 已移除该路径 |
| 1,284,120 | `panel/docs/images/admin.png` | 保留该路径 |
| 1,091,846 | `panel/theme/v2board/assets/umi.js` | 已移除该路径 |
| 851,894 | `panel/theme/v2board/assets/static/fa-solid-900.649208f1.svg` | 保留该路径 |
| 807,862 | `panel/theme/v2board/assets/components.async.js` | 已移除该路径 |
| 696,678 | `panel/theme/v2board/assets/static/fa-brands-400.91fd86e5.svg` | 保留该路径 |
| 442,067 | `panel/theme/Xboard/assets/umi.js.gz` | 已移除该路径 |
| 440,290 | `panel/docs/images/user.png` | 保留该路径 |
| 392,971 | `panel/theme/v2board/assets/umi.css` | 已移除该路径 |
| 365,623 | `panel/composer.lock` | 保留该路径 |

历史管理员密保卡截图已从候选源码移除，旧版本仍可在远端既有历史检索。如果仍有效，发布使用前必须作废并生成新卡。 [风险与轮换方法](RELEASE_CANDIDATE.md#敏感信息许可证与发布门槛)

## 优化前最大 100 个文件

表中列出当前复核的最大文件。优化后依然占用最多的是上游的管理端演示截图，以及旧主题的 Font Awesome 原始字体资源。

| # | 路径 | 优化前 B | 优化后 B | 用途 |
| ---: | --- | ---: | ---: | --- |
| 1 | `panel/docs/images/admin.png` | 1,284,120 | 1,284,120 | 上游文档截图 |
| 2 | `panel/theme/v2board/assets/static/fa-solid-900.649208f1.svg` | 851,894 | 851,894 | 第三方主题兼容资源 |
| 3 | `panel/theme/v2board/assets/static/fa-brands-400.91fd86e5.svg` | 696,678 | 696,678 | 第三方主题兼容资源 |
| 4 | `panel/docs/images/user.png` | 440,290 | 440,290 | 上游文档截图 |
| 5 | `panel/composer.lock` | 356,243 | 356,243 | 依赖锁定 |
| 6 | `panel/theme/v2board/assets/theme/green.css` | 271,738 | 271,738 | 第三方主题兼容资源 |
| 7 | `panel/theme/v2board/assets/theme/darkblue.css` | 266,648 | 266,648 | 第三方主题兼容资源 |
| 8 | `panel/theme/v2board/assets/theme/black.css` | 266,590 | 266,590 | 第三方主题兼容资源 |
| 9 | `panel/theme/v2board/assets/static/Simple-Line-Icons.ed67e5a3.svg` | 242,700 | 242,700 | 第三方主题兼容资源 |
| 10 | `panel/theme/v2board/assets/theme/default.css` | 227,508 | 227,508 | 第三方主题兼容资源 |
| 11 | `panel/frontend/admin/main.tsx` | 205,244 | 205,244 | 必要前端源码 |
| 12 | `panel/theme/v2board/assets/static/fa-solid-900.42e1fbd2.eot` | 192,122 | 192,122 | 第三方主题兼容资源 |
| 13 | `panel/theme/v2board/assets/static/fa-solid-900.896e20e2.ttf` | 191,836 | 191,836 | 第三方主题兼容资源 |
| 14 | `docs/AUDIT_FILES.tsv` | 174,572 | 174,955 | 审查台账 |
| 15 | `panel/theme/v2board/assets/static/fa-regular-400.6b5ed912.svg` | 146,492 | 146,492 | 第三方主题兼容资源 |
| 16 | `panel/theme/v2board/assets/static/fa-brands-400.14c590d1.eot` | 129,590 | 129,590 | 第三方主题兼容资源 |
| 17 | `panel/theme/v2board/assets/static/fa-brands-400.5e8aa9ea.ttf` | 129,284 | 129,284 | 第三方主题兼容资源 |
| 18 | `panel/docs/images/cn_admin.png` | 109,627 | 109,627 | 上游文档截图 |
| 19 | `panel/package-lock.json` | 99,409 | 99,409 | 依赖锁定 |
| 20 | `panel/theme/v2board/assets/static/fa-solid-900.3ded831d.woff` | 98,016 | 98,016 | 第三方主题兼容资源 |
| 21 | `panel/theme/v2board/assets/static/fa-brands-400.df02c782.woff` | 87,520 | 87,520 | 第三方主题兼容资源 |
| 22 | `internal/menu/install.go` | 83,104 | 83,104 | 必要源码 |
| 23 | `panel/theme/v2board/assets/static/Simple-Line-Icons.78f07e2c.woff` | 81,332 | 81,332 | 第三方主题兼容资源 |
| 24 | `panel/theme/v2board/assets/static/fa-solid-900.d6d8d5da.woff2` | 75,408 | 75,408 | 第三方主题兼容资源 |
| 25 | `panel/theme/v2board/assets/static/fa-brands-400.3e1b2a65.woff2` | 74,524 | 74,524 | 第三方主题兼容资源 |
| 26 | `AUDIT.md` | 66,043 | 66,043 | 文档 |
| 27 | `go.sum` | 62,171 | 62,171 | 依赖锁定 |
| 28 | `panel/docs/images/cn_user.png` | 60,089 | 60,089 | 上游文档截图 |
| 29 | `panel/theme/v2board/assets/static/Simple-Line-Icons.f33df365.eot` | 54,266 | 54,266 | 第三方主题兼容资源 |
| 30 | `panel/theme/v2board/assets/static/Simple-Line-Icons.d2285965.ttf` | 54,056 | 54,056 | 第三方主题兼容资源 |
| 31 | `deploy/vps.sh` | 48,189 | 48,189 | 必要部署资源 |
| 32 | `cores/xray.patch` | 41,919 | 41,919 | 核心补丁 |
| 33 | `internal/core/manager.go` | 40,553 | 40,553 | 必要源码 |
| 34 | `deploy/panel-ops.sh` | 38,198 | 38,198 | 必要部署资源 |
| 35 | `panel/docs/images/back-end-login.png` | 36,913 | 36,913 | 上游文档截图 |
| 36 | `panel/docs/images/one-click-node-addition.png` | 34,615 | 34,615 | 上游文档截图 |
| 37 | `LICENSE` | 34,498 | 34,498 | 许可证 |
| 38 | `panel/theme/v2board/assets/static/fa-regular-400.aa66d0e0.eot` | 34,394 | 34,394 | 第三方主题兼容资源 |
| 39 | `panel/theme/v2board/assets/static/fa-regular-400.285a9d2a.ttf` | 34,096 | 34,096 | 第三方主题兼容资源 |
| 40 | `docs/FULL_PROJECT_REVIEW.md` | 31,937 | 31,937 | 文档 |
| 41 | `panel/docs/images/front-desk-login.png` | 30,704 | 30,704 | 上游文档截图 |
| 42 | `panel/theme/v2board/assets/static/Simple-Line-Icons.0cb0b9c5.woff2` | 30,064 | 30,064 | 第三方主题兼容资源 |
| 43 | `panel/app/Protocols/ClashMeta.php` | 28,076 | 28,076 | 必要源码 |
| 44 | `internal/sync/loop.go` | 27,328 | 27,328 | 必要源码 |
| 45 | `panel/app/Protocols/SingBox.php` | 25,552 | 25,552 | 必要源码 |
| 46 | `deploy/node-ops.sh` | 25,446 | 25,446 | 必要部署资源 |
| 47 | `panel/app/Http/Controllers/V2/VasmaXConnectionController.php` | 25,200 | 25,200 | 必要源码 |
| 48 | `panel/app/Services/VasmaX/FlowPolicy.php` | 24,947 | 24,947 | 必要源码 |
| 49 | `install.sh` | 24,752 | 24,752 | 必要部署资源 |
| 50 | `cores/sing-box.patch` | 24,738 | 24,738 | 核心补丁 |
| 51 | `panel/app/Services/Plugin/PluginManager.php` | 24,312 | 24,312 | 必要源码 |
| 52 | `panel/database/migrations/2025_01_05_131425_create_v2_server_table.php` | 24,061 | 24,061 | 数据库兼容 |
| 53 | `panel/database/migrations/2023_03_19_000000_create_v2_tables.php` | 22,483 | 22,483 | 数据库兼容 |
| 54 | `internal/protocol/xray_vless.go` | 22,287 | 22,287 | 必要源码 |
| 55 | `panel/app/Protocols/Stash.php` | 21,598 | 21,598 | 必要源码 |
| 56 | `panel/resources/rules/app.clash.yaml` | 20,445 | 20,445 | 配置模板 |
| 57 | `cores/sing-box.dependencies.patch` | 20,004 | 20,004 | 核心补丁 |
| 58 | `panel/app/Models/Server.php` | 19,686 | 19,686 | 必要源码 |
| 59 | `cmd/vasmax/main.go` | 19,644 | 19,644 | 必要源码 |
| 60 | `panel/resources/rules/default.surge.conf` | 19,593 | 19,593 | 仓库元数据 |
| 61 | `deploy/VPS.md` | 19,381 | 19,381 | 文档 |
| 62 | `deploy/panel-web.sh` | 19,334 | 19,334 | 必要部署资源 |
| 63 | `flowcore/engine.go` | 19,237 | 19,237 | 必要源码 |
| 64 | `internal/sysinfo/health.go` | 18,868 | 18,868 | 必要源码 |
| 65 | `panel/app/Console/Commands/XboardInstall.php` | 18,757 | 18,757 | 必要源码 |
| 66 | `panel/frontend/admin/settings/plugins.tsx` | 18,745 | 18,745 | 必要前端源码 |
| 67 | `panel/resources/rules/default.surfboard.conf` | 18,505 | 18,505 | 仓库元数据 |
| 68 | `panel/app/Http/Controllers/V2/Admin/UserController.php` | 18,303 | 18,303 | 必要源码 |
| 69 | `internal/nginx/manager.go` | 18,104 | 18,104 | 必要源码 |
| 70 | `panel/docs/en/development/plugin-development-guide.md` | 17,975 | 17,975 | 文档 |
| 71 | `internal/rollback/manager.go` | 17,874 | 17,874 | 必要源码 |
| 72 | `internal/menu/protocol_menus.go` | 17,685 | 17,685 | 必要源码 |
| 73 | `internal/menu/tls.go` | 16,874 | 16,874 | 必要源码 |
| 74 | `panel/app/Protocols/General.php` | 16,862 | 16,862 | 必要源码 |
| 75 | `panel/theme/v2board/assets/static/fa-regular-400.5623624d.woff` | 16,804 | 16,804 | 第三方主题兼容资源 |
| 76 | `panel/app/Protocols/Shadowrocket.php` | 16,197 | 16,197 | 必要源码 |
| 77 | `internal/config/config.go` | 16,131 | 16,131 | 必要源码 |
| 78 | `flowcore/journal.go` | 15,748 | 15,748 | 必要源码 |
| 79 | `flowcore/control.go` | 15,738 | 15,738 | 必要源码 |
| 80 | `panel/app/Http/Controllers/V2/Admin/VasmaXOperationsController.php` | 15,732 | 15,732 | 必要源码 |
| 81 | `panel/app/Http/Controllers/V2/Admin/ConfigController.php` | 15,437 | 15,437 | 必要源码 |
| 82 | `panel/frontend/admin/PlansPage.tsx` | 15,406 | 15,406 | 必要前端源码 |
| 83 | `panel/app/Services/SubscriptionCatalog.php` | 15,117 | 15,117 | 必要源码 |
| 84 | `internal/security/reality.go` | 14,674 | 14,674 | 必要源码 |
| 85 | `internal/menu/tools.go` | 14,389 | 14,389 | 必要源码 |
| 86 | `CHANGELOG.md` | 13,808 | 13,927 | 文档 |
| 87 | `internal/nodeheartbeat/flow.go` | 13,770 | 13,770 | 必要源码 |
| 88 | `panel/theme/v2board/assets/static/fa-regular-400.ac21cac3.woff2` | 13,584 | 13,584 | 第三方主题兼容资源 |
| 89 | `internal/menu/subscription_menu.go` | 13,278 | 13,278 | 必要源码 |
| 90 | `docs/upstream/vasmax/README.md` | 13,217 | 13,217 | 文档 |
| 91 | `panel/app/Services/ThemeService.php` | 13,138 | 13,138 | 必要源码 |
| 92 | `docs/WEB_ACCESS_SETUP.md` | 13,065 | 13,065 | 文档 |
| 93 | `panel/app/Services/TrafficResetService.php` | 12,912 | 12,912 | 必要源码 |
| 94 | `panel/app/Services/ServerService.php` | 12,845 | 12,845 | 必要源码 |
| 95 | `panel/app/Protocols/Surge.php` | 12,659 | 12,659 | 必要源码 |
| 96 | `panel/README.md` | 12,653 | 12,653 | 文档 |
| 97 | `panel/frontend/admin/settings/system.tsx` | 12,513 | 12,513 | 必要前端源码 |
| 98 | `panel/app/Protocols/Clash.php` | 12,334 | 12,334 | 必要源码 |
| 99 | `panel/frontend/admin/admin.css` | 11,933 | 11,933 | 必要前端源码 |
| 100 | `panel/app/Http/Controllers/V2/Admin/StatController.php` | 11,889 | 11,889 | 必要源码 |

这份清单不包含 `.git` 内部文件。历史 Git 对象的体积见上文。
