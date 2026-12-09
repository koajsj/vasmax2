import { ResponsiveTable } from "./ResponsiveTable";
import { useState } from "react";
import { Button } from "./components/ui/button";
import { TrafficSignal } from "./TrafficSignal";
import { number, bytes, date } from "./display";
import { useScopedRead } from "./useScopedRead";

type RecordValue = Record<string, any>;

function ShortcutArrow() {
    return <svg aria-hidden="true" width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="1.5">
        <path d="M4 12 12 4M6 4h6v6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>;
}

export function DashboardPages({ section, request, canOpenNodes, onOpenNodes, canOpenTraffic, onOpenTraffic }: {
    section: "overview" | "traffic" | null;
    request: (path: string, init?: RequestInit) => Promise<RecordValue>;
    canOpenNodes: boolean; onOpenNodes: () => void;
    canOpenTraffic: boolean; onOpenTraffic: () => void;
}) {
    const [days, setDays] = useState("7");
    const [start, setStart] = useState("");
    const [end, setEnd] = useState("");
    const [appliedRange, setAppliedRange] = useState("days=7");
    const dashboardSection = section === "overview" || section === "traffic";
    const customRange = start && end ? new URLSearchParams({ start, end }).toString() : "";
    const customDraftPending = days === "custom" && customRange !== appliedRange;
    const snapshotRead = useScopedRead<RecordValue>(section === "overview" ? "dashboard/vasmax?scope=snapshot" : null, request);
    const trafficRead = useScopedRead<RecordValue>(
        dashboardSection ? `dashboard/vasmax?scope=traffic&${appliedRange}` : null, request,
    );
    const snapshot = snapshotRead.data;
    const traffic = trafficRead.data;
    if (section === null) return null;
    return <>
        {section === "overview" && snapshot && (
            <section className="overview-signal signal-surface" aria-labelledby="overview-signal-title">
                <div className="overview-signal-intro">
                    <p className="signal-kicker">NETWORK / SNAPSHOT</p>
                    <h2 id="overview-signal-title">接入快照</h2>
                    <p>采样读取：{date(snapshot.generated_at)}。不代表每个客户端都已连接。</p>
                    <div className="overview-actions">
                        <button type="button" onClick={snapshotRead.retry}>刷新快照</button>
                        {canOpenNodes && <button type="button" onClick={onOpenNodes}>查看节点 <ShortcutArrow /></button>}
                        {canOpenTraffic && <button type="button" onClick={onOpenTraffic}>查看流量 <ShortcutArrow /></button>}
                    </div>
                </div>
                <dl className="overview-signal-data">
                    <div><dt>在线节点</dt><dd>{number(snapshot.nodes?.fresh)}</dd></div>
                    <div><dt>登记设备</dt><dd>{number(snapshot.devices?.registered)}</dd></div>
                    <div><dt>在线连接</dt><dd>{number(snapshot.online_connections?.count)}</dd></div>
                </dl>
            </section>
        )}
        {section === "overview" && snapshotRead.pending && <p className="progress" role="status">正在读取接入快照…</p>}
        {section === "overview" && snapshotRead.error && <div className="alert error" role="alert">
            接入快照读取失败：{snapshotRead.error}{" "}
            <Button variant="outline" onClick={snapshotRead.retry}>重试快照</Button>
        </div>}
        {section === "overview" && snapshot && (
            <>
                {snapshot.online_connections?.measurement_status === "partial" && (
                    <p className="subtle">
                        在线快照覆盖 {number(snapshot.online_connections.covered_nodes)} / {number(snapshot.online_connections.total_nodes)} 个节点。
                        已观测 {number(snapshot.online_connections.observed_count)} 条连接，{number(snapshot.devices?.observed_online)} 台设备。
                    </p>
                )}
                <div className="metrics">
                    {[
                        ["用户总数", snapshot.accounts?.count],
                        [
                            "正常用户",
                            snapshot.accounts?.states?.enabled,
                        ],
                        ["封禁用户", snapshot.accounts?.states?.banned],
                        [
                            "停用用户",
                            snapshot.accounts?.states?.suspended,
                        ],
                        ["在线设备", snapshot.devices?.online],
                        ["在线用户", snapshot.accounts?.online],
                        ["异常节点", snapshot.nodes?.stale],
                        [
                            "今日域名数",
                            snapshot.today_access_audit
                                ?.observed_domains,
                        ],
                        [
                            "今日访问记录",
                            snapshot.today_access_audit
                                ?.accepted_events,
                        ],
                        [
                            "审计采集节点",
                            snapshot.today_access_audit
                                ?.active_collectors,
                        ],
                    ].map(([label, value]) => (
                        <div className="metric" key={String(label)}>
                            <span>{label}</span>
                            <strong>{number(value)}</strong>
                        </div>
                    ))}
                </div>
            </>
        )}
        {dashboardSection && <>
            <form className="toolbar wrap" onSubmit={(event) => {
                event.preventDefault();
                if (customRange && start <= end) setAppliedRange(customRange);
            }}>
                <label htmlFor="traffic-period">统计周期</label>
                <select id="traffic-period" value={days} onChange={(event) => {
                    const next = event.target.value;
                    setDays(next);
                    if (next !== "custom") setAppliedRange(`days=${next}`);
                }}>
                    <option value="1">今日</option>
                    <option value="7">最近 7 天</option>
                    <option value="30">最近 30 天</option>
                    <option value="custom">自定义日期</option>
                </select>
                {days === "custom" && <>
                    <input aria-label="开始日期" type="date" required value={start} onChange={(event) => setStart(event.target.value)} />
                    <input aria-label="结束日期" type="date" required min={start || undefined} value={end} onChange={(event) => setEnd(event.target.value)} />
                    <Button type="submit" disabled={!customRange || start > end || !customDraftPending}>应用日期</Button>
                    <span className="subtle">最多 90 天。托管按 UTC，兼容汇总按面板时区。</span>
                </>}
                {days !== "custom" && <Button type="button" variant="outline" disabled={trafficRead.pending} onClick={trafficRead.retry}>刷新流量</Button>}
            </form>
            {customDraftPending && <p className="subtle" role="status">日期尚未应用；流量仍按上次查询的区间显示。</p>}
            {trafficRead.pending && <p className="progress" role="status">正在读取所选区间的流量…</p>}
            {trafficRead.error && <div className="alert error" role="alert">
                流量读取失败：{trafficRead.error}{" "}
                <Button variant="outline" onClick={trafficRead.retry}>重试流量</Button>
            </div>}
        </>}
        {(section === "overview" || section === "traffic") && traffic?.managed_traffic && (
            <section className="panel">
                <h2>托管核心流量（UTC）</h2>
                <p>上行和下行合计使用核心适配器口径。Xray 端点写入由本地接口确认，管道计量按内部交接统计。未确认写入单独列出。</p>
                {traffic.managed_traffic.rows.length ? <div><ResponsiveTable label="托管核心流量">
                    <table>
                        <thead><tr><th scope="col">日期</th><th scope="col">上行</th><th scope="col">下行</th><th scope="col">Xray 端点写入（上 / 下行）</th><th scope="col">其中 Xray 管道计量</th><th scope="col">未确认上界</th></tr></thead>
                        <tbody>{traffic.managed_traffic.rows.map((row: RecordValue) => <tr key={row.day}>
                            <td>{row.day}</td><td>{bytes(row.upload_bytes)}</td>
                            <td>{bytes(row.download_bytes)}</td><td>{Number(row.xray_endpoint_upload_bytes) > 0 ? bytes(row.xray_endpoint_upload_bytes) : "—"} / {Number(row.xray_endpoint_download_bytes) > 0 ? bytes(row.xray_endpoint_download_bytes) : "—"}</td><td>{bytes(row.xray_pipe_bytes)}</td><td>{bytes(row.uncertain_bytes)}</td>
                        </tr>)}</tbody>
                    </table></ResponsiveTable>
                </div> : <p className="empty">这个区间暂无托管核心计量。</p>}
            </section>
        )}
        {section === "overview" && traffic && (
                <section className="panel">
                    <div className="panel-head">
                        <div>
                            <h2>节点流量</h2>
                            <p>
                                旧节点日汇总与签名计量合并显示。缺失日期、离线尾段和跨日采样可能造成不完整。
                            </p>
                        </div>
                        <strong>
                            {bytes(
                                traffic.traffic?.upload_bytes ==
                                    null ||
                                    traffic.traffic?.download_bytes ==
                                        null
                                    ? null
                                    : traffic.traffic.upload_bytes +
                                          traffic.traffic
                                              .download_bytes,
                            )}
                        </strong>
                    </div>
                    <TrafficSignal samples={Array.isArray(traffic.traffic?.trend) ? traffic.traffic.trend : []} formatBytes={bytes} />
                    <div><ResponsiveTable label="节点流量">
                        <table>
                            <thead>
                                <tr>
                                    <th>日期</th>
                                    <th>上传</th>
                                    <th>下载</th>
                                    <th>状态</th>
                                </tr>
                            </thead>
                            <tbody>
                                {traffic.traffic?.trend?.map(
                                    (row: RecordValue) => (
                                        <tr key={row.date}>
                                            <td>{row.date}</td>
                                            <td>
                                                {bytes(
                                                    row.upload_bytes,
                                                )}
                                            </td>
                                            <td>
                                                {bytes(
                                                    row.download_bytes,
                                                )}
                                            </td>
                                            <td>
                                                {row.measurement_status ===
                                                "partial"
                                                    ? row.partial_day
                                                        ? "今日未结束"
                                                        : "兼容汇总"
                                                    : "无样本"}
                                            </td>
                                        </tr>
                                    ),
                                )}
                            </tbody>
                        </table></ResponsiveTable>
                    </div>
                </section>
        )}
        {section === "traffic" && traffic && (
            <section className="panel">
                <h2>节点流量趋势</h2>
                <p>
                    旧节点日统计与签名采样的合计。缺失样本显示为未知，托管核心流量见上方。
                </p>
                <div><ResponsiveTable label="用户流量">
                    <table>
                        <thead>
                            <tr>
                                <th>日期</th>
                                <th>上传</th>
                                <th>下载</th>
                                <th>记录状态</th>
                            </tr>
                        </thead>
                        <tbody>
                            {traffic.traffic?.trend?.map(
                                (row: RecordValue) => (
                                    <tr key={row.date}>
                                        <td>{row.date}</td>
                                        <td>
                                            {bytes(row.upload_bytes)}
                                        </td>
                                        <td>
                                            {bytes(row.download_bytes)}
                                        </td>
                                        <td>
                                            {row.measurement_status ===
                                            "partial"
                                                ? "兼容汇总"
                                                : "未知"}
                                        </td>
                                    </tr>
                                ),
                            )}
                        </tbody>
                    </table></ResponsiveTable>
                </div>
            </section>
        )}
    </>;
}
