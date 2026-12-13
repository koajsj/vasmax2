import { useEffect, useRef, useState } from "react";
import { Button } from "./components/ui/button";
import type { AdminRequest } from "./AdminRoles";
import { Feedback, useOperation } from "./settings/controls";

type Node = {
    id: number;
    name: string;
    protocol: string;
    host: string;
    port: string | number;
    server_port: number;
    show: boolean;
    rate: number;
    group_ids: (string | number)[] | null;
    route_ids: (string | number)[] | null;
    required_core: string | null;
    managed: boolean;
    mode: "STRICT_MANAGED" | "LEGACY_COMPAT";
    online: boolean | null;
    flow_accounting: boolean;
    traffic_cutover_pending: boolean;
    maintenance_available: boolean;
    drained: boolean;
    operation_id: string | null;
    maintenance_applied_at: number | null;
    maintenance_error: string | null;
    signed_upload_bytes: string | number | null;
    signed_download_bytes: string | number | null;
    managed_upload_bytes: string | null;
    managed_download_bytes: string | null;
    managed_uncertain_bytes: string | number | null;
    managed_xray_pipe_bytes: string | number | null;
    managed_xray_endpoint_upload_bytes: string | number | null;
    managed_xray_endpoint_download_bytes: string | number | null;
};

const integerIds = (value: string) => value.split(",").map((id) => id.trim()).filter(Boolean).map(Number);
const nodeForm = (node: Node) => ({
    name: node.name,
    rate: String(node.rate),
    show: node.show,
    groups: (node.group_ids ?? []).join(","),
    routes: (node.route_ids ?? []).join(","),
});
const status = (node: Node) => {
    if (!node.operation_id) return "暂无维护操作";
    if (node.online !== true) return node.maintenance_applied_at
        ? `历史回执 ${new Date(node.maintenance_applied_at * 1000).toLocaleString()} · 当前执行状态未知`
        : "节点未在线确认";
    if (node.maintenance_error) return `节点返回失败（${node.maintenance_error}）`;
    return node.maintenance_applied_at
        ? `节点已确认 ${new Date(node.maintenance_applied_at * 1000).toLocaleString()}`
        : "等待节点回执";
};

export function NodeDetails({ id, request, editable, onChanged, onClose }: {
    id: number; request: AdminRequest; editable: boolean; onChanged: () => void; onClose: () => void;
}) {
    const [node, setNode] = useState<Node | null>(null);
    const operation = useOperation();
    const busy = operation.pending;
    const [loadError, setLoadError] = useState("");
    const [form, setForm] = useState<ReturnType<typeof nodeForm> | null>(null);
    const [revision, setRevision] = useState(0);
    const [loading, setLoading] = useState(true);
    const edited = useRef(false);
    const path = `vasmax/node-details/${id}`;

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        setLoadError("");
        void request(path, { signal: controller.signal }).then((data: Node) => {
            if (controller.signal.aborted) return;
            setNode(data);
            if (!edited.current) setForm(nodeForm(data));
        }).catch((err: Error) => {
            if (!controller.signal.aborted) setLoadError(err.message);
        }).finally(() => {
            if (!controller.signal.aborted) setLoading(false);
        });
        return () => controller.abort();
    }, [path, request, revision]);

    function update(subpath: string, method: string, payload: object, success: string) {
        if (loading) return;
        setLoadError("");
        void operation.run(async () => {
            const saved: Node = await request(path + subpath, { method, body: JSON.stringify(payload) });
            setNode(saved);
            if (!subpath) {
                edited.current = false;
                setForm(nodeForm(saved));
            }
            onChanged();
        }, success);
    }

    function changeForm(values: Partial<ReturnType<typeof nodeForm>>) {
        edited.current = true;
        setForm((current) => current && { ...current, ...values });
    }

    return <section className="panel">
        <div className="panel-head">
            <h2>节点详情 #{id}</h2>
            <div className="inline-actions">
                <Button variant="outline" disabled={busy || loading} onClick={() => setRevision((value) => value + 1)}>
                    {loading ? "读取中…" : "刷新状态"}
                </Button>
                <Button variant="outline" disabled={busy} onClick={onClose}>关闭详情</Button>
            </div>
        </div>
        <Feedback error={operation.error || loadError} message={operation.message} />
        {loading && <p role="status">正在读取节点详情…</p>}
        {node && <>
            <dl>
                <dt>协议与地址</dt><dd>{node.protocol} · {node.host} · {node.port} · 监听端口 {node.server_port}</dd>
                <dt>核心与身份</dt><dd>{node.required_core ?? "无托管核心"} · {node.managed ? "已配置节点签名" : "未配置节点签名"}</dd>
                <dt>凭证执行</dt><dd>
                    {node.mode === "STRICT_MANAGED" ? "严格托管模式" : "兼容模式 · 未确认本地到期能力，离线旧凭证可能继续使用"}
                    {" · "}{node.online === true ? "心跳正常" : node.online === false ? "节点离线" : "心跳未知"}
                </dd>
                <dt>今日适配器计量（UTC，上行 / 下行）</dt><dd>{node.managed_upload_bytes ?? "未知"} / {node.managed_download_bytes ?? "未知"} B</dd>
                {Number(node.managed_uncertain_bytes) > 0 && <>
                    <dt>未确认写入上界</dt><dd>{node.managed_uncertain_bytes} B</dd>
                </>}
                {Number(node.managed_xray_endpoint_upload_bytes) > 0 && <>
                    <dt>其中 Xray 上行端点写入</dt><dd>{node.managed_xray_endpoint_upload_bytes} B</dd>
                </>}
                {Number(node.managed_xray_endpoint_download_bytes) > 0 && <>
                    <dt>其中 Xray 下行端点写入</dt><dd>{node.managed_xray_endpoint_download_bytes} B</dd>
                </>}
                {node.traffic_cutover_pending && <>
                    <dt>计量切换</dt><dd>待对账。请核对旧写入方、待发队列和最后采样水位。</dd>
                </>}
                {Number(node.managed_xray_pipe_bytes) > 0 && <>
                    <dt>其中 Xray 管道计量</dt><dd>{node.managed_xray_pipe_bytes} B，可能包含未写至目标端点的字节。</dd>
                </>}
                <dt>今日签名流量（UTC，上行 / 下行）</dt><dd>{node.signed_upload_bytes ?? "未知"} / {node.signed_download_bytes ?? "未知"} B</dd>
                <dt>历史节点流量</dt><dd>历史 ID 归属未确认，保留在历史统计中。</dd>
                <dt>维护状态</dt><dd>{node.drained ? "面板已设置停用" : "面板允许使用"} · {status(node)}{node.operation_id && <small> {node.operation_id}</small>}</dd>
            </dl>
            {editable && form && <>
                <form className="toolbar wrap" onSubmit={(event) => {
                    event.preventDefault();
                    if (!window.confirm("保存节点配置？变更会在节点后续同步时应用。")) return;
                    void update("", "PATCH", {
                        name: form.name, show: form.show,
                        ...(!node.flow_accounting && { rate: Number(form.rate) }),
                        group_ids: integerIds(form.groups), route_ids: integerIds(form.routes),
                    }, "面板已保存。节点应用请看回执。");
                }}>
                    <label>名称 <input required disabled={busy} maxLength={100} value={form.name} onChange={(e) => changeForm({ name: e.target.value })} /></label>
                    {node.flow_accounting
                        ? <p className="subtle">托管核心按自身计量口径扣减额度。</p>
                        : <label>旧节点流量倍率 <input required disabled={busy} type="number" min="0" max="1000" step="0.001" value={form.rate} onChange={(e) => changeForm({ rate: e.target.value })} /></label>}
                    <label>分组 ID（逗号分隔） <input disabled={busy} value={form.groups} pattern="[0-9, ]*" onChange={(e) => changeForm({ groups: e.target.value })} /></label>
                    <label>路由 ID（逗号分隔） <input disabled={busy} value={form.routes} pattern="[0-9, ]*" onChange={(e) => changeForm({ routes: e.target.value })} /></label>
                    <label className="check"><input disabled={busy} type="checkbox" checked={form.show} onChange={(e) => changeForm({ show: e.target.checked })} />在订阅中显示</label>
                    <Button type="submit" disabled={busy || loading}>保存配置</Button>
                </form>
                {node.maintenance_available ? <Button variant="outline" disabled={busy || loading} onClick={() => {
                    const text = node.drained ? "恢复节点供后续同步使用？" : "将该节点移出订阅，并关闭该节点托管连接？";
                    if (window.confirm(text)) void update("/maintenance", "POST", { drained: !node.drained }, "维护策略已保存，等待节点回执。");
                }}>{node.drained ? "恢复节点" : "节点维护下线"}</Button> :
                    <p className="subtle">启用强制托管核心并配置签名身份后可使用维护下线。</p>}
            </>}
        </>}
    </section>;
}
