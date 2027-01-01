# 订阅中心接口

设备流量来自已登记凭证的记录，按 UTC 汇总。界面在 Xray 上行中标出已经确认的直连目标写入，合计仍可能包含管道计量。无归属的域名单列为未知。 [计量边界](../../../docs/FULL_PROJECT_REVIEW.md#xray-端点计量)

由同机向导初始化环境时，先将「个人 VPN」策略分配给账号。Hysteria2 或 AnyTLS 的设备订阅在该节点确认对应凭证之后可以生成，实际可用格式由协议和客户端导出能力决定。


> 当前 VasmaX2 [能力矩阵](../../../docs/CAPABILITIES.md)与[部署说明](../../../deploy/README.md)。

VasmaX2 的 Blade 个人中心在浏览器内生成并下载订阅二维码。下列 Laravel SVG／PNG API 供兼容调用方继续使用。严格模式下目录只展示具有当前受控核心策略回执的节点，节点同步中、离线或额度不足时目录可能暂为空。

下面的兼容 API 使用 Bearer 凭证。Blade 通过同源会话与 CSRF 调用 `POST /account/subscription/link` 取得当前账号或自有设备的链接。复制和二维码反馈跟随当前操作。兼容 API 的标准前缀是 `/api/v1`，配置自定义前缀时标准前缀仍保留。

| 方法和路径 | 用途 |
|---|---|
| `GET /api/v1/user/subscription` | 读取当前订阅目录 |
| `POST /api/v1/user/subscription/refresh` | 从当前用户、权限组和节点配置重新读取目录 |
| `POST /api/v1/user/subscription/reset` | 用 `current_password` 确认并轮换订阅令牌，返回新的目录 |
| `POST /api/v1/user/subscription/qr` | 用可选的 `format` 和 `protocol` 选择当前账户订阅并返回 `data.svg`、`data.url` |

兼容入口 `GET /api/v1/user/getSubscribe` 也检查账号状态、总量及 UTC 周期限额。账号不能签发订阅或没有安全的订阅地址时，沿用原来的字段名并将 `subscribe_url`、`token`、`uuid` 返回为 `null`。节点可用性和回执仍由目录与实际下载入口核对。

目录数据位于 `data`。`subscribe_url` 是客户端自动识别入口，`formats` 是可用的整组客户端格式。每个 `groups` 元素带有协议标识、节点数、节点名称及各格式的订阅链接。标准目录仅包含账户权限组中标记为显示、且序列化器支持的节点。账号订阅中的签名节点还需确认当前账号凭证。账号代理凭证轮换或首次回执尚未完成时，暂不提供该节点链接。设备订阅继续核对设备凭证版本。旧版客户端还会应用版本兼容过滤。Hysteria 1 和 Hysteria 2 分别使用 `hysteria` 和 `hysteria2`。

`status` 可为 `active`、`account_blocked`、`no_subscription`、`no_nodes`、`device_pending`、`expired`、`quota_exhausted`、`quota_unattributed` 或 `https_required`。缺少可导出节点时，目录返回 `no_nodes` 和空链接。生产环境的订阅链接使用配置中的 HTTPS 站点或订阅地址，设备链接使用站点地址。需要首次修改密码、会话过期或已停用等情况由账户鉴权处理。

| 目录状态 | 触发条件 | 接口与页面 |
|---|---|---|
| `quota_unattributed` | 为账号设置了日或月限额，对应 UTC 周期有 `unattributed_events > 0`。已确认用尽的额度优先返回 `quota_exhausted`。 | 鉴权及参数有效时，目录 HTTP 200，`data.status` 标明原因，`subscribe_url=null`、`node_count=0`、`formats/groups` 为空数组。用户端和管理端显示「本期流量待对账，订阅暂不可用」，管理端用量显示「实际用量未知，待对账」。 |

此状态下账号与设备均暂停发放链接。直接请求客户端订阅或单节点分享返回 403，生成二维码、下载二维码和 Blade 取链返回 422。FlowCore 不再为该账号续租，原有授权最迟在本地租约到期时停止，更新策略可提前拒绝。旧兼容核心离线时无法据此证明撤销。待受限周期均完成对账或自然进入无未归属事件的新周期，且额度、账号权限和当前节点凭证及租约回执均合格后恢复。跨日不会解除仍在当月的月配额限制。

设备接口的 `node_sync_confirmed` 仅在相关节点全部确认时为真。只要有节点对当前设备操作明确返回失败，`node_sync_failed` 就为真，部分节点成功时汇总状态仍为 `partial`。撤销失败或尚未确认时，面板已停发该设备的订阅，离线兼容节点仍可能接受旧凭证。

Blade 每次进入订阅页都会重新读取目录。查看、复制或生成二维码时，认证请求会再次核对当前账号、设备归属和节点状态。严格模式按设备凭证版本和当前有效租约核对回执。浏览器已经复制出去的链接仍应由服务端在访问时校验。 [设备订阅验收](../../../docs/VPS_ACCEPTANCE.md#主链路与计量)

显式格式链接在原订阅地址的基础上添加 `?format=...`。协议分组链接再添加 `&protocol=...`。原订阅地址和 V1 旧客户端订阅入口继续支持客户端请求头、`flag`、`types` 与 `filter` 的既有模式。单独修改节点配置后，客户端可用同一链接更新。使用带随机域名模式的配置时，刷新可能选择另一个已配置订阅域名。

旧客户端的 `types=hysteria2` 只返回 Hysteria 2。`types=hysteria` 保留整个 Hysteria 系列。只提供未知类型时返回空的节点集。

二维码在面板内部编码。订阅链接、目录和二维码响应禁用 HTTP 缓存，包含 `no-referrer` 响应头。反向代理或 CDN 中需要对订阅路径及旧入口的 `token` 查询参数配置日志脱敏。保护数据库与备份中的 `v2_user.token`，旧客户端和历史导出仍使用此兼容字段。

轮换会生成新的 128 位随机令牌。旧通用、格式、协议及设备链接在新请求中失效。轮换保留代理 UUID 和 Web 会话。已经导入客户端的连接配置仍含原代理凭证。

`POST /api/v1/user/subscription/qr/download` 使用与 SVG 预览相同的格式及协议入参，返回本地生成的 `image/png` 附件。目录同时返回当前账号摘要、配额、已用和剩余字节、设备登记数及最近一次订阅凭证更新的时间。生产目录只返回 HTTPS 链接。


源码部署后核对面板的 HTTPS 和已注册节点的签名租约，再进行设备订阅验收。安装器的 HTTP 或 systemd 本机检查只覆盖进程及 Web 入口。 [部署操作](../../../deploy/VPS.md)

## 主要格式覆盖

下表列出当前序列化器允许的主要类型。具体节点仍需满足账号权限、传输类型和客户端版本要求。协议组使用同一受保护的 SVG/PNG 二维码接口。

| 节点协议 | 通用 Base64 | Mihomo | sing-box JSON |
|---|---|---|---|
| VLESS | 支持 | 支持 | 仅允许序列化器支持的传输 |
| VMess | 支持 | 支持 | 支持 |
| Trojan | 支持 | 支持 | 支持 |
| Hysteria 1 | 支持 | 支持 | 支持 |
| Hysteria 2 | 支持 | 支持 | 支持 |
| TUIC | 支持 | 支持 | 支持 |
| AnyTLS | 支持 | 支持 | 支持 |
| SOCKS | 支持 | 支持 | 支持 |
| Shadowsocks | 支持 | 支持 | 支持 |
| HTTP | 支持 | 支持 | 支持 |
| Mieru | 无 | 支持 | 无 |
| NaiveProxy | 面板已有节点类型，序列化器未接入 | 面板已有节点类型，序列化器未接入 | 面板已有节点类型，序列化器未接入 |

原面板的 Clash、Shadowrocket、Surge、Stash、Loon、Quantumult X、Surfboard 和 Shadowsocks SIP008 也会按各自的序列化器能力进入目录。以上依据静态源码核对，客户端导入需另行验证。

默认 sing-box 模板会按客户端版本选择 DNS 和路由写法，明确识别为 1.13 或更高、以及无版本标识时使用当前默认写法。已有自定义模板沿用原内容。节点端独立生成的 sing-box 配置省略不支持的 XHTTP 出站。 [sing-box 迁移说明](https://sing-box.sagernet.org/migration/)

订阅只携带与格式、协议和设备授权相匹配的节点。Sing-box 内置模板按已识别的核心版本适配 DNS 与路由字段。已自定义的模板由部署者维护。 [Sing-box 迁移说明](https://sing-box.sagernet.org/migration/)

## Web 与设备订阅

- 首页进入 `/account`。页面允许选择账户或已经登记的设备身份、客户端格式和协议，复制实际 URL，在浏览器离线生成二维码并下载 PNG。页面脚本从本项目产物加载，二维码内容不发送给第三方。
- 账户目录一次返回采用面板现有订阅路由的 URL。带 `device=<device_id>` 的认证目录查询使用独立的 `/{subscribe_path}/device/{device_id}/{device_token}`，该 URL 不包含账户订阅令牌。设备流量与账户流量按独立代理凭证标签归属。
- 设备链接要求节点协议受支持、节点有近期签名心跳、且已应用该设备的当前凭证版本。严格托管时还要求有效的账号和设备流控租约。没有符合条件的节点时，目录返回 `device_pending`。节点收到下一次有效配置之前，已导入的旧代理凭证可能仍连接。
- 已确认的 VasmaX SOCKS 节点使用核心所需的账号或设备用户名，并单独传递代理密码。未确认的兼容节点仍使用原 SOCKS 序列化约定。
- 撤销、停用或轮换设备凭证后，旧设备 URL 立即停止更新。账户令牌轮换也会同时废止派生的设备 URL，原有代理设备 UUID 保持不变。轮换应用密钥会使设备 URL 重新计算。
- `POST /api/v1/user/subscription/share` 接收 `node_id`、`protocol` 和可选 `device`，对当前用户已授权节点返回单条通用分享 URI。需要条件的节点仍受对应序列化器限制。
- Xboard-Plus 已有 Naive 节点类型定义，当前目录序列化器未出具受支持的 NaiveProxy 分享。设备支持 VLESS、VMess、Trojan、Hysteria 2、TUIC、AnyTLS 和 SOCKS，名称和支持范围以服务端实际导出为准。
- 日与月已计量额度使用 UTC；管理总览继续使用面板时区。页面以未知展示无可靠在线信息；设备页面的最近活动来自核心流水与历史签名流量，当前在线设备来自新鲜连接快照。登录记录中的 IP 属于 Web 登录。补丁核心提供节点观测到的入站对端 IP。设备消息经 HMAC 验证后只保留最近一条，24 小时后不再返回并按日清理。该地址可能是上游代理地址。

登录和安全事件由 `GET /api/v1/user/loginHistory` 按当前账号分页。
旧主题的 `GET /api/v1/user/resetSecurity` 不再改变凭证。到 `/account` 输入当前密码后执行订阅令牌轮换。

自动识别与明确指定格式的链接都按序列化器能力过滤。设备凭证、Web 登录密码和订阅 Token 各有独立的生命周期。

设备仍有节点回执，但当前客户端版本、所选格式或过滤条件下没有可导出的节点时，设备订阅返回 HTTP 503，客户端应保留已有配置。请刷新订阅目录，并从对应格式一行复制链接。例如默认 Hysteria2 节点可选择支持 Hysteria2 的 Mihomo 客户端及「Mihomo / Clash Meta」格式。

配置了 `APP_DOMAIN` 的面板以 `https://主域名` 为设备订阅的根地址。`APP_URL` 须与这个地址一致，末尾的一个斜杠可省略。如果两个配置不匹配，设备订阅链接将不可用。更换域名后，在新地址重新登录并复制新链接，更新客户端原有订阅。设备凭证和订阅令牌沿用原生命周期。

自动识别订阅仅列出实际节点，额度信息继续通过目录与对应格式的元数据提供。

管理员清空客户端订阅模板后，该格式恢复使用仓库内置模板。仍有内容的自定义模板继续从数据库读取。
