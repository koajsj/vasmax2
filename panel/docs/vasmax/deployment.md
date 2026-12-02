# VasmaX 与 Xboard-Plus 部署、升级与恢复

> 第二轮交付记录。当前 VasmaX2 配置、数据面与过渡条件见 [部署说明](../../../deploy/README.md)。

当前 VasmaX2 通过同一修订的 PHP 与前端锁文件打包。旧后台资源按新部署文档配合校验清单单独提供。第二轮的原核心安装默认值及下方旧资产恢复步骤仅供历史查阅。 [当前旧后台接入步骤](../../../deploy/README.md#接入旧管理端)

本页命令供获得部署授权后使用。第二轮只交付源码和静态检查，未在任何服务器执行以下步骤。

## 部署前准备

1. 保存数据库一致性备份、面板 `.env`、现有 `APP_KEY` 和前端产物，保存节点的 `/etc/vasmax`、签名密钥、审计游标、签名计量账本、核心版本和 systemd 单元。备份限制读取权限并单独保管凭证。对数据库与节点配置在隔离环境排练恢复。
2. 面板沿用 PHP 8.2+、Laravel 12、具有 Argon2id 支持的 PHP、Composer、Redis 和项目支持的数据库。前端按锁文件使用 Node 22.12+ 或受支持的 LTS 版本。静态资源构建时需要 npm，PHP 生产容器运行时无需安装 Node。
3. 设置 `APP_DEBUG=false`、HTTPS 的 `APP_URL`、同源 API 和生产密钥。跨域保留显式的 `CORS_ALLOWED_ORIGINS`。根据实际拓扑配置 `TRUSTED_PROXY_CIDRS`，代理覆盖发送到后端的 `Forwarded` 或 `X-Forwarded-*`，防止客户端伪造 HTTPS、主机和 IP。
4. 在反向代理和 CDN 禁止缓存登录、账号、订阅与二维码 API。对订阅路径里的两类 token、旧节点查询参数及认证 HTTP Header 配置日志脱敏。应用层日志过滤不能替代代理、APM 或外置审计日志策略。
5. Xray Stats、sing-box V2Ray Stats 保持回环访问。未启用 sing-box Clash API 的公网管理端口。数据库和 Redis 使用私网、容器内网或本机 socket。检查实际部署的 IPv4、IPv6、TLS 证书、共享代理、SSH 和其他服务。VasmaX 更新不需要调整 SSH、防火墙默认策略、默认路由或 DNS。
6. 部署时选择实际核心版本并保存来源与校验值。仓库的核心安装原逻辑从 upstream release 获取产物，实际版本取决于安装日期、镜像和系统。先在隔离环境核验所选 sing-box 是否编译并启用了 V2Ray 统计接口。任何统计空窗都要保留为未知。

## 面板安装和升级

新安装可在准备好可写的工作目录和凭证后使用 `init.sh`。脚本使用已经可信安装的 Composer、Node 和 npm，安装锁定的前端依赖、生成 `public/build/manifest.json` 并调用面板安装。已有面板先备份并选择明确的发布修订。用 `update.sh` 更新该修订的依赖、资源和面板，脚本没有硬重置工作树或自动覆盖相邻目录。

容器构建从已选择的本地源码上下文打包，Node 构建阶段只把前端产物复制给 PHP 运行阶段。`compose.vasmax.sample.yaml` 将面板端口绑定到 `127.0.0.1:7001`，Redis 无宿主机端口映射。新站先完成初始化并准备 `.env` 后再用只读挂载运行。Redis 在该样例中的主机名为 `redis`，数据库需要另行配置可达的私网地址。保留持久存储，填充必要的生产密钥后再接 HTTPS 代理。旧 Compose 示例仍可用于其原有的容器布局。

面板先升级并执行受控迁移 `000001` 至 `000009`，重启或重新加载 Octane 后再升级节点。调整旧反向代理的缓存，使新版 Web 入口与同一版本的 `public/build` 一起发布。可获得相匹配的旧管理发布包时，单独恢复原版本资产，原管理后台及新模块并行可用。找不到匹配资产时，原管理员地址转入新模块，旧后台独有功能需要恢复其原发布资产。

| 入口 | 地址 |
| --- | --- |
| 原用户站与新增个人中心 | `/`、`/account` |
| 管理中心 | `/{secure_path}/vasmax` |
| 管理 API | `/api/v2/{secure_path}/vasmax/*`，原 V2 管理接口继续存在 |
| 用户登录、改密及订阅 | `/api/v1/passport/auth/login`、`/api/v1/user/changePassword`、`/api/v1/user/subscription` |
| 用户设备 | `/api/v2/user/devices` |
| 节点加签 API | `/api/v2/server/vasmax/{heartbeat,desired-state,apply,traffic,audit,connections}` |

旧节点配置查询仍可使用旧 UniProxy。Web 模块使用原 Sanctum Bearer，旧邮箱登录兼容。新增普通用户只要求用户名和初始密码。管理员的原验证码、密保卡及角色校验仍由 Laravel 执行。正式注册路径、V1、V2 注册持续拒绝直接请求。

## 节点升级、配置与审计

使用与本次面板接口一致的已批准节点制品。安装器默认保留原上游二进制发布源，已有本项目自己的发布制品后，可通过 `VASMAX_RELEASE_REPOSITORY=owner/repo` 指定下载来源。安装要求二进制匹配有效的 SHA256 清单。执行前记录原二进制、服务配置、节点密钥以及当前同步状态。

使用 `/api/v2/{secure_path}/server/vasmax/credentials/{serverId}` 配置节点签名密钥。规范节点 ID 取自 `v2_server.id`，可能与旧 UniProxy 节点编号不同。生成 32 字节高熵随机值的 64 位小写十六进制串，通过 HTTPS 配置，回执返回 `key_id`。将密钥放入服务账号所有的普通文件，权限为 `0600` 或 `0400`。轮换或吊销后旧密钥立即拒绝。节点必须配置正确的密钥和同步时钟，HTTPS 代理保留实际请求路径。

```yaml
node_heartbeat:
  key_id: "<面板返回的 key_id>"
  secret_file: /etc/vasmax/node-heartbeat.key
  signed_traffic: true
xray_access_audit:
  access_log: /var/log/xray/access.log
  time_zone: UTC
```

- `node_heartbeat` 启用签名心跳及签名账号和设备快照。节点断网时保持最后已工作的核心。VasmaX 不主动以缓存启动停止的签名托管核心。宿主机上单独配置的 systemd 自启仍可能运行最后写入的核心文件，运维应在隔离环境核对启动顺序。
- 启用 `signed_traffic` 前使用旧模式完成本地 `traffic.json` 上报，等旧入账任务排空，保存面板流量基线。第一次非清零采样建立基线。第一个签名批次落账开始拒绝该节点的旧流量提交。旧模式回退需要组织新的对账和切换，不能直接改回配置后继续计量。
- 签名流量缓存位于 `paths.cache/signed-traffic/traffic-ledger.json`。重启保留该目录，切换节点身份时不得把旧缓存当成另一个节点的计量。UTC 日月账户额度按服务端台账判断。跨日、跨重置、核心调用周期变化与离线尾段均可能留下部分观测。
- Xray 审计为自愿开启的同机文件采集。核心原生日志的 `access` 指向同一私有文件，文件权限建议 `0600` 或 `0640`。首启从文件末尾采集，重命名式日志轮换把上一代保存为 `.1`，采集器以后从 `paths.cache/xray-access-audit/checkpoint.json` 继续。运营侧设置容量、保留期、磁盘告警并保护备份。
- 面板审计原始事件默认 30 天，配额聚合默认 365 天，均可在管理中心配置。调度器执行裁剪。签名流量原始事件与批次指纹目前保留，归档需兼顾重复上报的账本证据。管理员审计查询最多七天，单次 CSV 最多 5,000 行。
- 备份归档不应记录明文用户密码或无关网站数据。访问记录只对被授权的管理员开放，公用告警渠道发送故障状态和量级即可。

### 可选的 sing-box 精确断连

使用带官方 `api` 服务的 sing-box 1.14+。连接契约按上游 v1.14.7 源码核对。需要一个独立的 64 位小写十六进制 API 密钥，以及由专用 CA 签发、包含 `127.0.0.1` IP SAN 的本机服务证书。将该 CA 的 PEM 与密钥文件路径填到节点配置的 `node_heartbeat` 下。密钥文件归 VasmaX 服务账户所有，权限为 `0400` 或 `0600`。

```yaml
  singbox_connection_secret_file: /etc/vasmax/singbox-connections.key
  singbox_connection_ca_file: /etc/vasmax/tls/singbox-api-ca.pem
```

在节点当前的 sing-box `services` 配置中加入下列对象。如果已有 `services` 数组，将对象加入原数组。VasmaX 现有的合并逻辑按整个 `services` 字段取值，独立分片内可以放唯一的完整数组。分片与 TLS 私钥仅对核心服务账户开放。管理端口保留在回环地址，不接反代或公共监听。

```json
{
  "services": [
    {
      "type": "api",
      "tag": "vasmax-connection-api",
      "listen": "127.0.0.1",
      "listen_port": 10087,
      "secret": "<与节点密钥文件相同的独立 API 密钥>",
      "tls": {
        "enabled": true,
        "certificate_path": "/etc/vasmax/tls/singbox-api.pem",
        "key_path": "/etc/vasmax/tls/singbox-api.key"
      }
    }
  ]
}
```

- 支持托管 Hysteria2、TUIC、AnyTLS、SOCKS5 入站内已认证并由核心跟踪的 TCP 和 UDP 代理流。一个共享传输可承载多条流。按账号下发的动作包含该账号的设备凭证及旧账号凭证，按设备的动作只匹配该设备凭证。客户端可重连或在已有复用传输上新开流。永久拒绝仍由撤销或封禁的凭证同步处理。
- 面板每节点展示最多 300 条，快照超过 40 秒按不可用处理。账号和设备操作在节点端查询完整视图，按启动时的匹配集逐条关闭，随后复查。核心确认加复查缺席表示该流已离开核心的活动视图，也可能在操作并发时自行结束。未覆盖节点、忙碌、失联、API 故障、新建流和未确认流保留各自结果。
- 命令只向当前节点密钥下发一次。已领取后节点丢失回执时显示未知，避免重放时误断客户端重连后的新流。调度器每日清理超过一天的快照和超过 30 天的断连回执。连接快照使用节点 ID、账号 ID、设备 ID、核心连接 ID 和传输类型，不上传源地址或访问目标。
- 关闭配置时先停用 VasmaX 的上述两个连接 API 路径配置，再从原数组移除 `vasmax-connection-api`，并按对应服务部署流程重新加载。管理界面在快照过期后标为暂不可用。 [sing-box API 配置](https://sing-box.sagernet.org/configuration/service/api/) · [上游关闭与快照实现](https://github.com/SagerNet/sing-box/blob/v1.14.7/daemon/started_service.go)

## 验收、回滚和卸载

在授权的隔离环境分别检查浏览器账号创建、角色隔离、密码撤销、订阅导入、节点签名同步、Xray 与 sing-box 连接、日月用量、重试及滚动重启。确认同一批次重发只入账一次，重复重置不会清除新流量，设备撤销后失效，部分节点离线显示未确认。单独检查迁移后的旧支付、工单、套餐、主题、Octane、队列与调度。

回滚前停止新写入并保存切换后的原始计量和审计数据。根据恢复备份还原同一修订的应用、数据库、原管理静态资源、节点二进制及配置。旧版本无法解释新增的无邮箱账号、周期配额和部分认证数据。账本迁移的 down 明确要求备份恢复，避免在已有账本的数据上执行破坏性迁移。恢复后核对设备凭证和旧令牌是否仍符合当前控制策略。

VasmaX 默认卸载保留配置及流量审计缓存，只有显式 `--purge` 才删除项目数据。卸载仅自动移除已确认归属的核心单元及带 VasmaX 标记的 Nginx 和 iptables 规则。旧版未标记的规则和共享 Nginx 保留，确实需要移除时由运维依据部署清单逐项确认。手动验证宿主机尚在生效的 sysctl 策略和独立服务。
