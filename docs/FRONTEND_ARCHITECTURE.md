# VasmaX2 前端架构

| 入口 | 技术 | 职责 |
| --- | --- | --- |
| `/`、`/account` | Laravel Blade、Alpine CSP、Tailwind CSS | 登录、账户总览、设备、订阅、公告和账户安全 |
| `/admin/` | React、TypeScript、Shadcn UI、Tailwind CSS | 管理账号、设备、节点、访问策略、审计和系统配置 |
| `/api/v1/…`、`/api/v2/…` | Laravel API | 既有管理端、节点和兼容客户端契约 |

旧管理路径继续进入 React。用户子域名和管理员子域名复用同一 Laravel 后端，浏览器使用当前来源。路由保留原有域名与 HTTPS 配置。 [网站配置](WEB_ACCESS_SETUP.md)

## Blade 页面与数据

页面在 `panel/resources/views/portal/`。登录、总览、订阅、设备、安全和公告均由 Laravel 渲染。总览查询当前账号、已入账配额和签名连接覆盖。设备页按当前分页查询流量，分别显示已观测和未知状态，停用、恢复、轮换与撤销均沿用设备服务和节点回执。订阅只展示目录中受支持的协议和格式。公告从已有发布接口读取，历史记录按账号归属查询。

`DashboardController` 组织页面数据，变更通过 CSRF 表单发送到各自的 Portal 控制器。其中设备、改密和订阅操作复用现有服务及 API 控制器的校验和业务逻辑。React 管理端继续使用各自的 API、验证码及角色权限。

## Alpine 与视觉语言

Alpine 负责密码显隐、表单反馈、验证码交互、邮件链接确认及订阅链接和二维码工具。授权、配额、设备归属和节点结果由 Laravel 决定。二维码复用 `qrcode`，按操作加载模块，从当前有效链接在本地生成 PNG。

Blade 的 Tailwind 扫描范围只包含自己的模板与组件。React 同样使用独立的 Tailwind 扫描范围，保留自己的基础样式。React 与 Blade 共用 `panel/frontend/shared/tokens.css` 中的字体、颜色与圆角，Blade 使用本地 Lucide 图标。两端没有额外的浏览器 CDN 依赖，已有外部验证码仅在管理员配置对应供应商时加载。 [Alpine CSP 构建](https://alpinejs.dev/advanced/csp)

## 认证和凭证

Blade 登录复用现有 Laravel 登录服务、密码哈希、账户状态校验和 Sanctum 令牌撤销。服务端加密会话保管用户的认证令牌，浏览器获取 Secure、HttpOnly、SameSite=Lax 的会话 Cookie。首次托管安装使用现有 Redis 保存会话，已有配置沿用原服务端会话驱动。表单由 Laravel 检查 CSRF。强制改密会话只能改密或退出。修改密码后重新登录。已有 API 凭证继续按原有规则有效，切换自旧 SPA 的浏览器首次访问 Blade 时需登录以建立新会话。

订阅 URL 和节点分享 URI 只在用户主动查看或导出时从认证端点返回。页面与该响应使用 `no-store`、`no-referrer`，链接和图片不写入浏览器持久存储。代理 UUID、设备凭证和订阅令牌的生命周期保持独立。 [订阅说明](../panel/docs/vasmax/subscription-center.md)

## 构建、部署与回滚

`panel/vite.config.ts` 包含 React 与 Blade 交互脚本两个入口。Docker 的 Node 阶段生成 `public/build`，PHP 镜像仅复制生产资产。启动面板时使用 PHP Octane、队列和调度进程。源码原先已无常驻 Node 或单独的 Vue 服务，迁移移除的是浏览器 SPA 及其构建入口。

托管安装和更新在镜像切换前发布同一镜像的哈希资源。新生成的 Nginx 站点直接从 `/var/lib/vasmax2-web/static/build/assets` 读取，经 Octane 回退兼容手工代理和历史资源路径。静态发布保留旧哈希文件供打开中的页面和回滚版本访问。已有自管 Nginx 配置由运维者保留和审阅，具体路径见 [VPS 指南](../deploy/VPS.md)。模板与应用镜像的 `manifest.json` 对外保持关闭。

## 旧前端移除记录

本轮移除了原一份 Vue SFC、入口 TypeScript 和样式文件，共三份自有用户端源码。移除了旧 Xboard 主题的 Vue 打包 JavaScript、两份压缩版和三份独立启动文件。主题元数据、视觉资产和一个转向用户中心的入口保留，兼容主题管理记录。清理了 Vue、Naive UI、Vue Vite 插件、Vue 类型检查工具和相应的专用依赖。Vue Router 和 Pinia 随旧 Xboard 打包件退出。Alpine CSP 包依赖的 `@vue/reactivity` 和 `@vue/shared` 仍在锁文件中，供 Alpine 的底层响应式使用。 [npm 依赖锁](../panel/package-lock.json)

旧 v2board 主题的交易界面应用包也已移除。Xboard 与 v2board 兼容模板统一链接到 Blade 用户中心。

迁移范围为源码及静态检查。资源体积、CPU 与内存变化、浏览器交互和真实 VPS 行为尚未进行运行测量。
