import { ResponsiveTable } from "./ResponsiveTable";
import React, { type Dispatch, type SetStateAction } from "react";
import { Button } from "./components/ui/button";
import { number, bytes, date, stateLabel } from "./display";

type RecordValue = Record<string, any>;
const leaseLabels: Record<string, string> = {
    valid: "租约有效", expiring: "租约即将到期", expired: "租约已过期", unknown: "凭证状态未知",
};
function rateStatus(status?: string): string {
    const labels: Record<string, string> = {
        unavailable: "暂无可用确认", applied: "已确认", pending: "等待节点回执", partial: "部分节点已确认",
        confirmed: "已确认", expired: "授权已过期", failed: "应用失败", closing: "撤销待确认", blocked: "策略未授权",
    };
    return status ? labels[status] ?? status : "等待节点回执";
}
type Pane<T> = { data: T | null; pending: boolean; error: string; retry: () => void };
type DeviceList = { items: RecordValue[]; page: number; has_more: boolean };
type UserDetailProps = {
    detail: RecordValue; accountPolicy: RecordValue | null;
    policyRead: Pane<RecordValue>; devicesRead: Pane<DeviceList>;
    deviceTrafficRead: Pane<{ devices: RecordValue[] }>;
    devices: RecordValue[]; deviceTraffic: Record<string, RecordValue>;
    detailDevicePage: number; setDetailDevicePage: Dispatch<SetStateAction<number>>;
    prefix: string;
    request: (url: string, init?: RequestInit) => Promise<RecordValue>;
    send: (url: string, body: object, method?: string, headers?: HeadersInit) => Promise<RecordValue>;
    action: (url: string, body: object, confirmation: string, success: string, method?: string) => Promise<void>;
    run: (fn: () => Promise<unknown>, success?: string) => Promise<unknown>;
    closeDetail: () => void; onConnections: () => void; onEdit: () => void;
    onResetPassword: () => void; onAudit: () => void; onChanged: () => void;
    onDevicePolicy: (policy: RecordValue) => void; onMessage: (message: string) => void;
};

export function UserDetail({
    detail, accountPolicy, policyRead, devicesRead, deviceTrafficRead, devices,
    deviceTraffic, detailDevicePage, setDetailDevicePage,
    prefix, request, send, action, run, closeDetail, onConnections, onEdit, onResetPassword,
    onAudit, onChanged, onDevicePolicy, onMessage,
}: UserDetailProps) {
    const registration = React.useRef<{ intent: string; key: string } | null>(null);
    const privileged = detail.is_admin || detail.is_staff;
    const editable = !privileged && detail.state !== "closed";
    const canIssueCredentials = editable && detail.state === "active";
    return <>
        <div className="toolbar wrap">
            <Button
                variant="ghost"
                onClick={closeDetail}
            >
                ← 返回用户列表
            </Button>
            <h2>
                {detail.username ||
                    detail.email ||
                    `用户 ${detail.id}`}
            </h2>
            <span className="status">
                {stateLabel(detail.state)}
            </span>
            {editable && <Button variant="outline" onClick={onEdit}>编辑</Button>}
            <Button
                variant="outline"
                onClick={onConnections}
            >
                管理在线连接
            </Button>
        </div>
        <div className="columns">
            <section className="panel">
                <h2>账号资料</h2>
                <dl>
                    <dt>用户 ID</dt>
                    <dd>{detail.id}</dd>
                    <dt>邮箱</dt>
                    <dd>{detail.email || "未设置"}</dd>
                    <dt>有效期</dt>
                    <dd>{date(detail.expired_at)}</dd>
                    <dt>流量配额</dt>
                    <dd>{bytes(detail.transfer_enable)}</dd>
                    <dt>已用流量</dt>
                    <dd>
                        {bytes(
                            Number(detail.u || 0) +
                                Number(detail.d || 0),
                        )}
                    </dd>
                    <dt>上传 / 下载 / 总速率配置</dt>
                    <dd>
                        {detail.upload_mbps ?? "—"} /{" "}
                        {detail.download_mbps ?? "—"} /{" "}
                        {detail.speed_limit ?? "—"} Mbps
                    </dd>
                    <dt>速率执行状态</dt>
                    <dd>
                        {accountPolicy ? rateStatus(accountPolicy.status || accountPolicy.rate_enforcement) : "未收到状态"}
                    </dd>
                    {([
                        ["daily", "今日"],
                        ["monthly", "本月"],
                    ] as const).map(([period, label]) => {
                        const summary = detail.quota_summary?.[period];
                        const measurement = summary?.measurement_status;
                        let used = "暂无可核对的计量记录";
                        if (summary?.unattributed_events > 0) {
                            used = "实际用量未知，待对账";
                        } else if (measurement === "uncertain") {
                            used = "仅有未确认流量";
                        } else if (measurement === "recorded") {
                            used = bytes(summary.used_bytes);
                        }
                        return <React.Fragment key={period}>
                            <dt>{label}配额 / 已入账</dt>
                            <dd>
                                {bytes(detail[`${period}_quota_bytes`])} / {used}
                                {summary?.exhausted ? "，本期配额已用尽" : ""}
                                {measurement !== "uncertain" && summary?.uncertain_events > 0
                                    ? "，另有未确认流量" : ""}
                            </dd>
                        </React.Fragment>;
                    })}
                    <dt>设备数量上限</dt>
                    <dd>{number(detail.device_limit)}</dd>
                    <dt>备注</dt>
                    <dd>{detail.remarks || "—"}</dd>
                </dl>
                <p className="notice">
                    日/月用量采用 UTC。托管节点的速率和连接数限制以有效策略回执为准。缺少回执的节点无法确认执行状态。
                </p>
            </section>
            <section className="panel">
                <h2>账号授权回执</h2>
                <p>
                    回执只确认已应用的代理认证变更。离线节点的执行结果仍需等待。
                </p>
                <div><ResponsiveTable label="节点下发与执行">
                    <table>
                        <thead>
                            <tr>
                                <th>节点</th>
                                <th>应允许代理认证</th>
                                <th>同步状态</th>
                                <th>应用时间</th>
                            </tr>
                        </thead>
                        <tbody>
                            {(
                                detail.node_operations ?? []
                            ).map((op: RecordValue) => (
                                <tr key={op.server_id}>
                                    <td>{op.name}</td>
                                    <td>
                                        {op.desired_enabled
                                            ? "允许"
                                            : "拒绝"}
                                    </td>
                                    <td>
                                        {!op.desired_enabled && op.status !== "applied" && <strong>撤销待确认 · </strong>}
                                        {(
                                            {
                                                applied:
                                                    "已应用",
                                                failed: "应用失败",
                                                pending:
                                                    "等待回执",
                                                awaiting_node:
                                                    "等待节点拉取",
                                                offline:
                                                    "节点离线",
                                                unmanaged:
                                                    "旧节点 / 无回执",
                                            } as RecordValue
                                        )[op.status] ||
                                            op.status}
                                    </td>
                                    <td>
                                        {date(
                                            op.applied_at,
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table></ResponsiveTable>
                    {!detail.node_operations?.length && (
                        <p className="empty">
                            没有关联节点。
                        </p>
                    )}
                </div>
            </section>
            <section className="panel">
                <h2>账号操作</h2>
                {privileged && <p>请由账号本人在个人中心的「账户安全」中验证当前密码后改密。</p>}
                {detail.state === "closed" && <p>账号已关闭，不能恢复。历史记录仍可查阅。</p>}
                <div className="actions">
                    {editable && <Button variant="outline" onClick={onResetPassword}>重置登录密码</Button>}
                    <Button
                        variant="outline"
                        onClick={() =>
                            void run(async () => {
                                const result = await send(`${prefix}/user/refreshSubscription`, { id: detail.id });
                                const labels: Record<string, string> = {
                                    active: "可用",
                                    account_blocked: "账号已停用",
                                    expired: "账号已到期",
                                    no_subscription: "无有效订阅",
                                    no_nodes: "无可用节点",
                                    quota_exhausted: "配额已用尽",
                                    quota_unattributed: "本期流量待对账，订阅暂不可用",
                                    https_required: "需要配置 HTTPS",
                                };
                                if (typeof result?.status !== "string" || !Number.isSafeInteger(result.node_count) || result.node_count < 0) {
                                    throw new Error("服务端未返回有效的订阅状态。");
                                }
                                onMessage(`当前订阅状态为「${labels[result.status] ?? result.status}」，可用节点 ${result.node_count} 个。`);
                            })
                        }
                    >
                        检查订阅状态
                    </Button>
                    {editable && <Button
                        variant="outline"
                        onClick={() =>
                            void action(
                                `${prefix}/user/resetSubscription`,
                                {
                                    id: detail.id,
                                    confirm: true,
                                },
                                "轮换订阅令牌？账号和设备的旧订阅链接都会失效。",
                                "订阅令牌已轮换，用户可重新获取账号和设备的订阅链接。",
                            )
                        }
                    >
                        重置订阅令牌
                    </Button>}
                    {detail.can_reset_traffic && <Button
                        variant="outline"
                        onClick={() =>
                            void action(
                                `${prefix}/vasmax/users/${detail.id}/reset-traffic`,
                                {
                                    confirm: true,
                                    expected_reset_count:
                                        detail.reset_count,
                                },
                                "清零账号的累计上传和下载？日、月配额用量和历史记录会保留。",
                                "累计用量已清零，节点同步状态请另行确认。",
                            )
                        }
                    >
                        重置流量
                    </Button>}
                    <Button
                        variant="outline"
                        onClick={onAudit}
                    >
                        查看访问记录
                    </Button>
                    {editable && [
                        "active",
                        "suspended",
                        "banned",
                        "closed",
                    ].filter((s) => s !== detail.state && !(s === "active" && detail.state === "expired")).map((s) => (
                        <Button
                            key={s}
                            variant={
                                s === "banned" ||
                                s === "closed"
                                    ? "destructive"
                                    : "outline"
                            }
                            onClick={() => {
                                const reason =
                                    s === "active"
                                        ? ""
                                        : window.prompt(
                                              "请输入操作原因",
                                          );
                                if (
                                    s !== "active" &&
                                    !reason?.trim()
                                )
                                    return;
                                void action(
                                    `${prefix}/user/state`,
                                    {
                                        id: detail.id,
                                        state: s,
                                        reason,
                                    },
                                    s === "banned"
                                        ? "封锁账号并撤权？旧会话和订阅会立即失效，旧代理凭据等节点应用后失效。恢复账号不会恢复旧凭据。"
                                        : s === "closed"
                                            ? "永久关闭账号并撤销凭证？关闭后不能恢复，历史记录会保留。"
                                            : `确认将账号设为${stateLabel(s)}？节点可能仍在同步。`,
                                    s === "banned"
                                        ? "面板已封锁并撤销旧凭据。节点等待同步，已有连接尚未确认断开。"
                                        : "账号状态已保存，等待节点确认。",
                                );
                            }}
                        >
                            {
                                (
                                    {
                                        active: "恢复账号",
                                        suspended:
                                            "停用账号",
                                        banned: "封锁并撤权",
                                        closed: "关闭账号",
                                    } as RecordValue
                                )[s]
                            }
                        </Button>
                    ))}
                </div>
            </section>
        </div>
        {policyRead.pending && <p className="progress" role="status">正在读取账号策略…</p>}
        {policyRead.error && <div className="alert error" role="alert">
            账号策略读取失败：{policyRead.error}{" "}
            <Button variant="outline" onClick={policyRead.retry}>重试策略</Button>
        </div>}
        {accountPolicy && (
            <section className="panel">
                <h2>节点策略执行状态</h2>
                <p>
                    以下为 {date(accountPolicy.observed_at)} 的回执快照。兼容节点离线后，旧凭证可能继续使用。
                    {" "}<Button variant="outline" onClick={policyRead.retry} disabled={policyRead.pending}>刷新租约</Button>
                </p>
                <div><ResponsiveTable label="节点策略执行">
                    <table>
                        <thead>
                            <tr>
                                <th>节点 / 核心</th>
                                <th>状态</th>
                                <th>
                                    上传 / 下载 / 总速率
                                </th>
                                <th>连接上限</th>
                                <th>应用 / 租约到期</th>
                                <th>等待关闭</th>
                                <th>错误</th>
                            </tr>
                        </thead>
                        <tbody>
                            {accountPolicy.nodes?.map(
                                (node: RecordValue) => (
                                    <tr
                                        key={node.server_id}
                                    >
                                        <td>
                                            {node.server_id}{" "}
                                            /{" "}
                                            {node.core ||
                                                "—"}
                                        </td>
                                        <td>
                                            {node.mode === "STRICT_MANAGED" ? "严格托管模式" : "兼容模式"}
                                            <small>{node.online === false ? "节点离线 · " : ""}
                                                {leaseLabels[node.lease_status] ?? leaseLabels.unknown}
                                            </small>
                                            <small>{rateStatus(node.status)}</small>
                                        </td>
                                        <td>
                                            {node.upload_mbps ??
                                                "—"}{" "}
                                            /{" "}
                                            {node.download_mbps ??
                                                "—"}{" "}
                                            /{" "}
                                            {node.total_mbps ??
                                                "—"}{" "}
                                            Mbps
                                        </td>
                                        <td>
                                            {node.connection_limit ??
                                                "—"}
                                        </td>
                                        <td>
                                            {date(
                                                node.applied_at,
                                            )}
                                            <small>
                                                {date(
                                                    node.lease_expires_at,
                                                )}
                                            </small>
                                        </td>
                                        <td>
                                            {number(
                                                node.pending_closures,
                                            )}
                                        </td>
                                        <td>
                                            {node.error ||
                                                "—"}
                                        </td>
                                    </tr>
                                ),
                            )}
                        </tbody>
                    </table></ResponsiveTable>
                </div>
            </section>
        )}
        {!privileged && <section className="panel">
            <div className="panel-head">
                <div>
                    <h2>设备</h2>
                    <p>节点状态以实际确认结果为准。</p>
                </div>
                <Button
                    variant="outline"
                    disabled={!canIssueCredentials}
                    onClick={() => {
                        const name =
                            window.prompt("设备名称（上次结果不明时请重填相同名称和类型）");
                        if (!name) return;
                        const type = window.prompt(
                            "设备类型（小写字母、数字或下划线）",
                            "other",
                        );
                        if (!type) return;
                        void run(async () => {
                            const intent = JSON.stringify([detail.id, name, type]);
                            if (registration.current?.intent !== intent) {
                                registration.current = { intent, key: crypto.randomUUID() };
                            }
                            const device = await send(
                                `${prefix}/user/${detail.id}/devices`,
                                { name, type },
                                "POST",
                                {
                                    "Idempotency-Key": registration.current.key,
                                },
                            );
                            if (!device?.id) throw new Error("未收到设备编号，请先核对列表再重试。");
                            registration.current = null;
                            onChanged();
                            if (device.status !== "enabled") {
                                throw new Error("此前登记的设备已停用或撤销，本次没有新建设备。请核对列表。");
                            }
                            if (device.node_sync_failed) throw new Error("设备已登记，有节点报告应用失败。请检查节点配置。");
                            onMessage(device.node_sync_confirmed ? "设备已登记，节点已确认。" : "设备已登记，等待节点同步。");
                        });
                    }}
                >
                    添加设备
                </Button>
            </div>
            {devicesRead.pending && <p role="status">正在读取第 {detailDevicePage} 页设备…</p>}
            {devicesRead.error && <div className="alert error" role="alert">
                设备列表读取失败：{devicesRead.error}{" "}
                <Button variant="outline" onClick={devicesRead.retry}>重试设备</Button>
            </div>}
            {deviceTrafficRead.pending && <p role="status">正在读取本页设备流量…</p>}
            {deviceTrafficRead.error && <div className="alert error" role="alert">
                本页设备流量读取失败：{deviceTrafficRead.error}{" "}
                <Button variant="outline" onClick={deviceTrafficRead.retry}>重试流量</Button>
            </div>}
            {devicesRead.data && <>
            <div><ResponsiveTable label="账号设备列表">
                <table>
                    <thead>
                        <tr>
                            <th>设备</th>
                            <th>状态</th>
                            <th>节点同步</th>
                            <th>今日上行 / 下行 / 合计</th>
                            <th>本月上行 / 下行 / 合计</th>
                            <th>累计上行 / 下行 / 合计</th>
                            <th>最近流量采样</th>
                            <th>创建时间</th>
                            <th>操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        {devices.map((d) => (
                            <tr key={d.id}>
                                <td>
                                    <strong>
                                        {d.name}
                                    </strong>
                                    <small>
                                        {d.type} · {d.id}
                                    </small>
                                </td>
                                <td>{d.status === "enabled" ? "已启用" : "已停用"}</td>
                                <td>
                                    {d.node_sync_failed
                                        ? (d.status === "enabled" ? "有节点应用失败" : "有节点撤销失败，旧凭证可能仍有效")
                                        : d.status !== "enabled" && !d.node_sync_confirmed
                                            ? "撤销待确认"
                                            : rateStatus(d.node_sync_status)}
                                </td>
                                {(
                                    [
                                        "daily",
                                        "monthly",
                                        "total",
                                    ] as const
                                ).map((period) => {
                                    const bucket =
                                        deviceTraffic[
                                            d.id
                                        ]?.[period];
                                    if (
                                        !bucket ||
                                        bucket.measurement_status ===
                                            "unavailable"
                                    )
                                        return (
                                            <td
                                                key={period}
                                            >
                                                {deviceTrafficRead.pending ? "读取中" : "未知"}
                                            </td>
                                        );
                                    if (bucket.measurement_status === "uncertain") {
                                        return <td key={period}>仅有未确认写入</td>;
                                    }
                                    const uncertain =
                                        BigInt(
                                            bucket.uncertain_upload_bytes ||
                                                "0",
                                        ) > 0n ||
                                        BigInt(
                                            bucket.uncertain_download_bytes ||
                                                "0",
                                        ) > 0n;
                                    return (
                                        <td key={period}>
                                            {
                                                bucket.upload_bytes
                                            }{" "}
                                            /{" "}
                                            {
                                                bucket.download_bytes
                                            }{" "}
                                            /{" "}
                                            {String(
                                                BigInt(
                                                    bucket.upload_bytes,
                                                ) +
                                                    BigInt(
                                                        bucket.download_bytes,
                                                    ),
                                            )}{" "}
                                            B
                                            {(Number(bucket.xray_endpoint_upload_bytes) > 0 || Number(bucket.xray_endpoint_download_bytes) > 0) && (
                                                <small className="subtle">
                                                    Xray 端点写入 {bytes(Number(bucket.xray_endpoint_upload_bytes) > 0 ? bucket.xray_endpoint_upload_bytes : null)} / {bytes(Number(bucket.xray_endpoint_download_bytes) > 0 ? bucket.xray_endpoint_download_bytes : null)}
                                                </small>
                                            )}
                                            {uncertain && (
                                                <small>
                                                    另有未确认字节
                                                </small>
                                            )}
                                        </td>
                                    );
                                })}
                                <td>
                                    {date(d.last_seen_at)}
                                </td>
                                <td>
                                    {date(d.created_at)}
                                </td>
                                <td>
                                    <div className="inline-actions">
                                        <button
                                            disabled={!editable}
                                            onClick={() =>
                                                void run(
                                                    async () =>
                                                        onDevicePolicy(
                                                            await request(
                                                                `${prefix}/vasmax/devices/${d.id}/flow-policy`,
                                                            ),
                                                        ),
                                                )
                                            }
                                        >
                                            设备限速
                                        </button>
                                        <button
                                            onClick={() => {
                                                const name =
                                                    window.prompt(
                                                        "新的设备名称",
                                                        d.name,
                                                    );
                                                if (name)
                                                    void action(
                                                        `${prefix}/user/${detail.id}/devices/${d.id}`,
                                                        {
                                                            name,
                                                        },
                                                        "确认修改设备名称？",
                                                        "设备名称已更新。",
                                                        "PATCH",
                                                    );
                                            }}
                                        >
                                            改名
                                        </button>
                                        <button
                                            disabled={!canIssueCredentials && d.status !== "enabled"}
                                            onClick={() =>
                                                void action(
                                                    `${prefix}/user/${detail.id}/devices/${d.id}/state`,
                                                    {
                                                        enabled:
                                                            d.status !==
                                                            "enabled",
                                                        expected_credential_version:
                                                            d.credential_version,
                                                    },
                                                    d.status ===
                                                        "enabled"
                                                        ? "停用设备？面板将停止发放，旧凭证失效需等待节点执行。"
                                                        : "恢复设备并签发新凭证？用户需重新导入订阅。",
                                                    "设备状态已保存，等待节点同步。",
                                                    "PUT",
                                                )
                                            }
                                        >
                                            {d.status ===
                                            "enabled"
                                                ? "停用"
                                                : "恢复"}
                                        </button>
                                        <button
                                            disabled={!canIssueCredentials || d.status !== "enabled"}
                                            onClick={() =>
                                                void action(
                                                    `${prefix}/user/${detail.id}/devices/${d.id}/rotate`,
                                                    {
                                                        expected_credential_version:
                                                            d.credential_version,
                                                    },
                                                    "轮换设备凭证？旧凭证将在节点应用后失效。",
                                                    "凭证已轮换，等待节点同步。",
                                                )
                                            }
                                        >
                                            轮换凭证
                                        </button>
                                        <button
                                            onClick={() =>
                                                void action(
                                                    `${prefix}/user/${detail.id}/devices/${d.id}`,
                                                    {},
                                                    "撤销该设备？",
                                                    "面板已移除设备，节点撤销待确认。",
                                                    "DELETE",
                                                )
                                            }
                                        >
                                            撤销
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table></ResponsiveTable>
                {!devices.length && detailDevicePage === 1 && <p className="empty">尚无设备</p>}
            </div>
            <div className="pagination" aria-label="设备列表分页">
                <Button variant="outline" disabled={detailDevicePage <= 1} onClick={() => setDetailDevicePage((n) => n - 1)}>上一页</Button>
                <span>第 {detailDevicePage} 页</span>
                <Button variant="outline" disabled={!devicesRead.data.has_more} onClick={() => setDetailDevicePage((n) => n + 1)}>下一页</Button>
            </div>
            </>}
            {devicesRead.error && detailDevicePage > 1 &&
                <Button variant="ghost" onClick={() => setDetailDevicePage((n) => n - 1)}>返回上一页</Button>}
        </section>}

    </>;
}
