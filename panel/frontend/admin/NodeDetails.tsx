import React, { useEffect, useState } from "react";
import { Button } from "./components/ui/button";
import type { AdminRequest } from "./AdminRoles";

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
    maintenance_available: boolean;
    drained: boolean;
    operation_id: string | null;
    maintenance_applied_at: number | null;
    maintenance_error: string | null;
    upload_bytes: string | null;
    download_bytes: string | null;
    managed_upload_bytes: string | null;
    managed_download_bytes: string | null;
};

const integerIds = (value: string) => value.split(",").map((id) => id.trim()).filter(Boolean).map(Number);
const status = (node: Node) => {
    if (!node.operation_id) return "暂无维护操作";
    if (node.maintenance_error) return `节点返回失败（${node.maintenance_error}）`;
    return node.maintenance_applied_at
        ? `节点已确认 ${new Date(node.maintenance_applied_at * 1000).toLocaleString()}`
        : "等待节点回执";
};

export function NodeDetails({ id, request, editable, onChanged, onClose }: {
    id: number; request: AdminRequest; editable: boolean; onChanged: () => void; onClose: () => void;
}) {
    const [node, setNode] = useState<Node | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [message, setMessage] = useState("");
    const [form, setForm] = useState({ name: "", rate: 1, show: false, groups: "", routes: "" });
    const path = `vasmax/node-details/${id}`;

    useEffect(() => {
        const controller = new AbortController();
        setNode(null);
        setError("");
        setMessage("");
        void request(path, { signal: controller.signal }).then((data: Node) => {
            if (controller.signal.aborted) return;
            setNode(data);
            setForm({
                name: data.name, rate: Number(data.rate), show: data.show,
                groups: (data.group_ids ?? []).join(","), routes: (data.route_ids ?? []).join(","),
            });
        }).catch((err: Error) => {
            if (!controller.signal.aborted) setError(err.message);
        });
        return () => controller.abort();
    }, [path, request]);

    async function update(subpath: string, method: string, payload: object, success: string) {
        if (busy) return;
        setBusy(true);
        setError("");
        setMessage("");
        try {
            setNode(await request(path + subpath, { method, body: JSON.stringify(payload) }));
            setMessage(success);
            onChanged();
        } catch (err) {
            setError((err as Error).message);
        } finally {
            setBusy(false);
        }
    }

    async function refresh() {
        setBusy(true);
        setError("");
        try {
            setNode(await request(path));
        } catch (err) {
            setError((err as Error).message);
        } finally {
            setBusy(false);
        }
    }

    return <section className="panel">
        <div className="panel-head">
            <h2>节点详情 #{id}</h2>
            <div className="inline-actions">
                <Button variant="outline" disabled={busy} onClick={() => void refresh()}>刷新状态</Button>
                <Button variant="outline" disabled={busy} onClick={onClose}>关闭详情</Button>
            </div>
        </div>
        {error && <p className="alert error" role="alert">{error}</p>}
        {message && <p className="alert success" role="status">{message}</p>}
        {!node && !error && <p role="status">加载节点详情…</p>}
        {node && <>
            <dl>
                <dt>协议与地址</dt><dd>{node.protocol} · {node.host} · {node.port} · 监听端口 {node.server_port}</dd>
                <dt>核心与身份</dt><dd>{node.required_core ?? "无托管核心"} · {node.managed ? "已配置节点签名" : "未配置节点签名"}</dd>
                <dt>今日核心计量（UTC，上行 / 下行）</dt><dd>{node.managed_upload_bytes ?? "未知"} / {node.managed_download_bytes ?? "未知"} B</dd>
                <dt>今日旧节点统计（UTC，单列显示）</dt><dd>{node.upload_bytes ?? "未知"} / {node.download_bytes ?? "未知"} B</dd>
                <dt>维护状态</dt><dd>{node.drained ? "面板已设置停用" : "面板允许使用"} · {status(node)}{node.operation_id && <small> {node.operation_id}</small>}</dd>
            </dl>
            {editable && <>
                <form className="toolbar wrap" onSubmit={(event) => {
                    event.preventDefault();
                    if (!window.confirm("保存节点配置？变更会在节点后续同步时应用。")) return;
                    void update("", "PATCH", {
                        name: form.name, rate: form.rate, show: form.show,
                        group_ids: integerIds(form.groups), route_ids: integerIds(form.routes),
                    }, "面板已保存。节点应用请看回执。");
                }}>
                    <label>名称 <input required maxLength={100} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} /></label>
                    <label>流量倍率 <input required type="number" min="0" max="1000" step="0.001" value={form.rate} onChange={(e) => setForm({ ...form, rate: Number(e.target.value) })} /></label>
                    <label>分组 ID（逗号分隔） <input value={form.groups} pattern="[0-9, ]*" onChange={(e) => setForm({ ...form, groups: e.target.value })} /></label>
                    <label>路由 ID（逗号分隔） <input value={form.routes} pattern="[0-9, ]*" onChange={(e) => setForm({ ...form, routes: e.target.value })} /></label>
                    <label className="check"><input type="checkbox" checked={form.show} onChange={(e) => setForm({ ...form, show: e.target.checked })} />在订阅中显示</label>
                    <Button type="submit" disabled={busy}>保存配置</Button>
                </form>
                {node.maintenance_available ? <Button variant="outline" disabled={busy} onClick={() => {
                    const text = node.drained ? "恢复节点供后续同步使用？" : "将该节点移出订阅，并关闭该节点托管连接？";
                    if (window.confirm(text)) void update("/maintenance", "POST", { drained: !node.drained }, "维护策略已保存，等待节点回执。");
                }}>{node.drained ? "恢复节点" : "节点维护下线"}</Button> :
                    <p className="subtle">启用强制托管核心并配置签名身份后可使用维护下线。</p>}
            </>}
        </>}
    </section>;
}
