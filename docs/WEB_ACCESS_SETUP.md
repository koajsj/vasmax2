# VasmaX2 网站地址与 HTTPS

React 节点详情按签名节点身份展示当前流量。旧节点归属未确认时，从历史报表按原协议和 ID 查询。用户中心与客户端兼容接口共用安全订阅 URL 构造，生产地址要求 HTTPS。 [归属处置](FULL_PROJECT_REVIEW.md#历史节点归属)

首次同机部署使用本文的托管 Nginx 模式时，可为选定的本机 VPN 协议复用同域名证书。网站 URL、代理端口和云安全组分别按实际配置核对。 [个人 VPN 安装](PERSONAL_VPN_SETUP.md)


默认使用一个域名。Blade 用户中心在 `https://你的域名/`，React 管理后台在 `https://你的域名/admin/`。两个界面由同一个 Laravel 面板提供，调用所在域名上的 API。原有 `/account` 和旧管理入口仍可用。

## 1. 准备域名、DNS 和 VPS

1. 选择自己管理的域名或子域名。以下使用 `panel.example.com` 表示面板主域名。
2. 在 VPS 控制台确认公网 IPv4。添加 A 记录指向该地址。若 VPS 具备可从公网访问的 IPv6，可添加指向它的 AAAA 记录。仅 IPv6 时可以没有 A 记录。启用多个入口域名时，每个域名使用同样的地址规则。
3. 等待解析生效。托管模式把主域名的 A 和 AAAA 与本机网卡匹配，也复核各入口解析。VPS 使用 NAT 时从云控制台查询公网地址并显式输入。使用公共 CDN 代理时，托管模式会拒绝与 VPS 不一致的 DNS 结果。签发阶段可使用 DNS-only 记录，或选用外部反代并按该反代的规则配置证书。
4. 在 VPS 云安全组和宿主机策略中允许访问 TCP 80 和 443。HTTP-01 验证和续期都使用 80。已独立运行的 UFW 可由安装向导经确认添加专用应用档案。面板内部端口默认为 `127.0.0.1:7001`。同机节点用独立协议端口。已有节点证书若使用 standalone HTTP-01，应先改用该节点支持的 DNS 验证或 webroot。 [Let's Encrypt HTTP-01](https://letsencrypt.org/docs/challenge-types/#http-01-challenge)

## 2. 接入一键安装器

先准备 [VPS 基础要求](../deploy/VPS.md#初次准备)、支持 HTTPS 的系统 Nginx（含 HTTP real-IP 模块）、`dig`、Python 3、OpenSSL，自动签证书时还需要 Certbot。现有 Nginx 的 `http` 配置应加载 `/etc/nginx/conf.d/*.conf`。只安装代理节点时使用 `--mode node`，不需要网站依赖。

默认同机部署直接使用 [README 的一键安装命令](../README.md#一键安装)。下面的命令适用于单独安装面板，需要替换示例域名，并按运维手册选择已审阅的版本。安装器默认检测公网地址并签发证书，首次设置无需邮箱。如需为支持的 ACME 客户端注册联系人，可显式传入 `--panel-acme-email`。证书到期状态以本机检查为准。 [VPS 安装与维护](../deploy/VPS.md#安装和-https) · [Let's Encrypt 证书到期通知](https://letsencrypt.org/docs/expiration-emails/)

```bash
sudo bash ./install.sh vps install --github-https --mode panel --panel-domain panel.example.com --allow-panel-migrations
```

- 同机部署改用 `--mode all`。手动指定地址时，传入与 A 和 AAAA 对应的 `--panel-ipv4`、`--panel-ipv6`。可通过 `--panel-port` 指定宿主机回环端口，容器 Web 端口为 `7001`。
- 要为两类用户提供独立入口，可加 `--panel-admin-domain admin.example.com` 与 `--panel-user-domain app.example.com`，也可只配其中一个。管理员域名的首页跳往同域名的 `/admin/`；所有配置域名都使用各自的同源 API 和浏览器会话。主域名仍可打开两个入口。旧管理 API 路径设置变更后，需要重新加载面板进程，浏览器入口仍为 `/admin/`。
- 要复用现有可信证书，给出 `--panel-cert-file` 和 `--panel-key-file` 的绝对路径。证书需覆盖所有入口，证书及路径应受 root 保护，私钥仅 root 可读。现有证书由原运维流程续期，更新后重载 Nginx。
- 已经由其他 Nginx、负载均衡或受信任的 CDN 终止 TLS 时，选用 `--panel-web-mode external`。安装器仍设置域名和 Laravel 配置，并生成 `/etc/vasmax2/panel/nginx.conf.example` 供审阅。部署者在自己的代理上配置 HTTPS 和 Host，验证网站后再公开使用。
- 首次安装可交互输入主域名、反代模式、地址和初始管理员凭证。非交互式自动化使用 [VPS 文档的参数](../deploy/VPS.md) 及 root 私有密码文件。升级沿用现有网站配置。安装中断后，先按 `recover` 提示核对事务。

## 3. Nginx、Laravel 和前端路由

托管模式把站点写入 `/etc/nginx/conf.d/vasmax2-panel.conf`。HTTP 签发阶段只服务 ACME challenge。安装可信证书后，不带查询参数的公开入口可以跳转 HTTPS，其他明文请求在入口被拒绝。已有同域名站点或人工修改过的同名配置需要先由部署者处理。写入后会检查 Nginx 是否实际加载该文件，再启动或重载 Nginx。失败时恢复该次操作前的配置。

| 浏览器请求 | 实际处理位置 |
| --- | --- |
| `/`、`/account` | Blade 用户中心 |
| `/admin/` | React 管理后台及其登录页 |
| `/admin/?section=users`、`/?section=devices` | Blade 由 Laravel 渲染指定栏目，React 从地址读取栏目，刷新保留栏目 |
| `/build/` | Vite 输出的 JS、CSS 和前端资源 |
| `/api/v1/…`、`/api/v2/…` | Laravel API，管理 API 继续使用 `/api/v2/{secure_path}/…` |
| `/s/…` | 默认订阅前缀，沿用当前面板订阅路径配置 |

Nginx 以 HTTP/1.1 反代到回环端口，站点上传上限 4 MiB，连接超时 5 秒，读写超时 65 秒。Compose 面板使用 Octane，Web 根为容器内 `/www/public`，对应源码的 `panel/public/`。托管 Nginx 另外从宿主机发布区直供带哈希的 Vite 静态资源。HTTP 的文件服务只用于 ACME challenge。仅不带查询参数的首页、管理入口和账户入口跳转到 HTTPS；HTTP API 和订阅等其他路径不转发，也不在响应中回显原 URL。普通站点请求不使用 Monorepo 作为文件根。MySQL、Redis 只在 Compose 内部网络通信。面板 WebSocket 默认关闭，两套前端和节点 HTTPS API 可在此模式运行。

节点的可选静态站点使用独立的 `/usr/share/nginx/vasmax-site`。已有节点保留旧 Nginx 配置及原有站点内容。需要使用新目录时，在维护窗口重新生成该节点的自有 Nginx 配置。节点反代生成器需要支持独立 `http2` 指令的 Nginx；旧版本应从已验证的软件源升级，菜单不会自动导入第三方软件源的签名密钥。可选的 WARP 安装也只从宿主已配置的可信源安装，不再创建第三方源。

托管 Nginx 核对 Host，并重建 `X-Forwarded-For`、`X-Forwarded-Proto` 和 `X-Forwarded-Port`。Laravel 只接受配置的代理来源。安装器将 Compose 两个专用网桥的宿主机 IPv4 网关设为可信地址。外部代理应在实际边缘验证 Host、替换客户端提供的转发头、关闭带凭证的 URL 日志和页面/API 缓存，并仅在可信链路上转发真实地址。 [Nginx 代理头](https://nginx.org/en/docs/http/ngx_http_proxy_module.html#proxy_set_header)

## 4. 生产变量、Cookie、CSRF 和权限

VPS 安装器写入 `/etc/vasmax2/panel/panel.env`。自行维护的安装可以按以下含义配置。

| 环境变量 | 生产配置 |
| --- | --- |
| `APP_ENV`、`APP_DEBUG` | `production`、`false` |
| `APP_URL`、`APP_DOMAIN` | `https://panel.example.com`、`panel.example.com`。主 URL 用于生成订阅和外发链接 |
| `APP_ADMIN_DOMAIN`、`APP_USER_DOMAIN` | 可选精确主机名，留空即可使用单域名 |
| `TRUSTED_PROXY_CIDRS` | 实际反代地址或受控网段，Docker 回环发布场景可用精确网桥网关 |
| `SESSION_SECURE_COOKIE`、`SESSION_SAME_SITE` | `true`、`lax`。Laravel 的会话 Cookie 配置使用 HttpOnly |
| `SESSION_DOMAIN`、`ASSET_URL` | 保持未设置，确保 Cookie 为 host-only，静态资源跟随当前入口 |
| `CORS_ALLOWED_ORIGINS` | 同源部署保持空值 |
| `APP_HSTS` | 托管模式开启；自管模式在正式 HTTPS 稳定后开启 |

Blade 用户中心使用 Laravel 加密会话和表单 CSRF。浏览器的会话 Cookie 保持 HttpOnly、Secure 和 SameSite=Lax。React 管理端继续通过 `Authorization` 发送 Sanctum Bearer 凭证。不同主机名分别建立浏览器会话。管理接口保持后端管理员角色、权限、登录限速及既有验证码和密保卡流程。用户可使用管理员创建的账号，或在 HTTPS 的 `/register` 页面凭管理员签发的一次性邀请码建号。登录后可改密码、管理设备及复制或扫码导入订阅。

缺少 `APP_ENV` 时，应用与会话均采用生产默认值。即使没有设置 `APP_DOMAIN`，生产模式也拒绝明文 HTTP；不要用开发模式绕过。托管安装仍显式写入生产环境与 Secure Cookie。订阅操作按需通过同源请求取得凭证，并在触发按钮附近显示结果。

用户能打开个人中心但订阅目录为空时，可从管理端核对该账号或设备的签名应用回执、有效配额及节点心跳。轮换凭证须等待节点确认后再获取新配置。 [订阅状态](../panel/docs/vasmax/subscription-center.md)

管理 API 响应不允许缓存。新增管理操作日志仅保存路由模板、操作者、时间、来源 IP、HTTP 状态、数字目标 ID，以及断开连接操作的经校验摘要；不再复制请求正文，也不会自动删除已有日志。

不要在客户端关闭证书验证（`allowInsecure` / `skip-cert-verify`）。面板 HTTPS 不会自动给节点协议加密：节点也必须使用带服务端认证的安全配置。TLS 保护传输内容但不能阻止旁观者记录流量元数据，也不能保护已失陷的服务器或客户端。

远程订阅的添加与拉取仅支持 HTTPS。旧 HTTP 来源仍可在菜单中删除，但不再拉取；请替换或删除后重新发布。如果曾用 HTTP 传输过带令牌的订阅链接，请轮换相关凭据。

管理员密保卡的格值属于登录凭证。面板的历史文档只描述操作，当前工作区不再包含完整卡片图片。

## 5. 证书续期与状态

自动签发的证书及私钥只保存在 VPS 的 `/var/lib/vasmax2-web/letsencrypt/`。专用 systemd timer 每日检查两次。续期使用同一个 HTTP-01 webroot；证书更新后检查并重载 Nginx，续期和重载失败会写入 systemd 日志，证书剩余不足 14 天时会提示。维护者应按需把失败日志接入已有告警系统。无需在镜像中携带私钥，也无需为面板证书重启代理核心。 [Certbot 续期](https://eff-certbot.readthedocs.io/en/stable/using.html#renewing-certificates)

实际部署后可查询以下状态。

```bash
sudo systemctl list-timers vasmax2-panel-renew.timer
sudo journalctl -u vasmax2-panel-renew.service
sudo bash /var/lib/vasmax2/current/install.sh vps verify-https
sudo bash /var/lib/vasmax2/current/install.sh vps verify-https --ipv6
sudo bash /var/lib/vasmax2/current/install.sh vps admin-url
```

IPv6 验证仅在发布 AAAA 后执行。托管安装会先经本机 HTTPS 检查证书和两个入口。管理端「VPS 运维」显示宿主机最近一次采集的证书到期时间。续期后可用 `verify-https` 或 `status` 刷新。部署者仍需从 VPS 外的浏览器确认公网路由、登录、设备管理、订阅下载和页面刷新。

## 6. 常见访问错误

| 现象 | 排查 |
| --- | --- |
| 无法访问或证书签发失败 | 核对 A/AAAA、80/443 云规则、Nginx 监听、已有站点冲突及 ACME challenge 是否可达。 |
| 421 | 请求主机名不在站点和 Laravel 的允许列表中，或协商的 TLS 版本低于要求。 |
| 502/504 | 检查 Compose 面板状态、回环端口、代理超时和 Nginx 取源日志策略。 |
| 503 或资源找不到 | 确认面板镜像包含 `public/build/manifest.json` 和同批次静态资源，且生产环境没有 Vite 热更新文件。 |
| 登录失败或生成了 HTTP 链接 | 核对代理覆盖的 HTTPS 头、实际的代理网关、`APP_URL`、浏览器所在域名及访问权限。域名变化后需要在新来源登录。 |

## 7. 域名更换与代理回滚

1. 先封存并核对部署备份，保留旧域名、站点和证书。让新域名解析到 VPS，准备覆盖所有新入口的可信证书。若本机节点仍使用旧域名和网站证书，新证书须同时覆盖节点使用的 TLS 名称，或为节点保留能续期的独立证书。 [备份与恢复](../deploy/VPS.md#备份恢复和回滚)
2. 以同一模板为基础，在维护窗口更新 `server_name`、严格 Host 校验表达式和证书路径。IPv6 与回环端口应跟实际值一致。继续使用托管站点时，保留站点文件首行的管理标记及 root 所有权，禁止其他账号写入。托管备份要求 `server_name` 中的域名与面板设置一致，`proxy_pass` 指向 `http://127.0.0.1:PANEL_PORT`，证书和私钥各声明一次。若使用 include、多组证书或外部代理，将 `VASMAX_WEB_MODE` 设为 `external`，并单独备份代理配置和全部证书依赖。如果改用自备证书，同步设置 `VASMAX_WEB_CERT_FILE` 和 `VASMAX_WEB_KEY_FILE`。新续期流程确认正常后，再停用旧站点的续期任务。 [Nginx 模板](../deploy/nginx/panel.conf.example)
3. 同步修改 `APP_URL`、`APP_DOMAIN` 及使用的 `APP_ADMIN_DOMAIN`、`APP_USER_DOMAIN`、`VASMAX_WEB_IPV4`、`VASMAX_WEB_IPV6`。把 `APP_URL` 写成 `https://新主域名`，`APP_DOMAIN` 只填新主域名。设备订阅使用该 HTTPS 站点根地址，末尾的一个斜杠可省略。保留应用密钥、数据库和设备凭证。检查并重载 Nginx，再用下方命令仅重建面板容器，使 Laravel 读取更新后的环境文件。
4. 在节点的 `/etc/vasmax/config.yaml` 中修改 `api_host`，保持节点身份、签名密钥和 WAL 配对。若同时更换 VPN 域名，还需同步节点公布的主机名、TLS SNI 和证书。使用固定新版运维入口执行 `vps restart`，使节点按启动时读取新配置，再核对签名回执。同步调整后台显式设置的账号订阅域名及邮件或 Telegram 回调。 [固定运维入口](../deploy/VPS.md#更新及日常操作)
5. 用 `vps verify-https` 核对主域名配置、证书与两个页面。使用者在新域名登录，打开 **订阅中心**，选择原有设备并复制与客户端匹配的链接。在客户端替换原订阅的完整 URL，再刷新并连接一次。若客户端无法编辑 URL，或当前配置来自本地文件，先用新链接从 URL 导入并确认可连接，再删除旧配置。旧地址在下线后将无法刷新。若切换失败，恢复旧环境、站点、节点配置、证书引用和续期设置，检查并重载 Nginx，用下方 Compose 命令载入旧设置，并重启节点服务。按旧 DNS 缓存时间保留回退窗口。

使用托管 Compose 的部署，在目标 VPS 上只刷新 Web、队列和调度所在的面板容器。

```bash
sudo docker --host unix:///var/run/docker.sock compose --project-name vasmax2-panel \
  --env-file /etc/vasmax2/panel/panel.env --env-file /etc/vasmax2/panel/mysql-root.env \
  -f /var/lib/vasmax2/current/deploy/panel.compose.yaml up -d --no-deps --force-recreate panel
```

在面板永久卸载且回环端口将另作他用时，先停用对应 Nginx 站点及专用续期 timer。保留配置和证书用于恢复。

## 8. 上线安全检查

从 VPS 外部分别验证 IPv4 和已启用的 IPv6。检查错误 Host 无法访问平台，伪造转发头无法改变生成地址，HTTP 无法调用登录或管理员接口。确认静态路径不能读取 `.env`、`.git`、依赖目录、私钥、备份、数据库、WAL 与日志。核对公网只有预期网站和节点端口，代理日志不含订阅路径、查询和认证头。把配置校验和浏览器验收分别记录。
