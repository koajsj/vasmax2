import { ResponsiveTable } from "./ResponsiveTable";
import React, { useEffect, useMemo, useRef, useState } from "react";
import { Button } from "./components/ui/button";

import type { AdminRequest } from "./AdminRoles";
import { Feedback, Result, post, useOperation, useResource } from "./settings/controls";
type PageProps = { request: AdminRequest };
type Choice = { id: number; name: string };

const pageSize = 20;
const resetMethods = [
    ["", "跟随系统设置"], ["0", "每月 1 日"], ["1", "按月重置"],
    ["2", "不重置"], ["3", "每年 1 月 1 日"], ["4", "按年重置"],
];

function Modal({ title, children, onClose, saving = false }: React.PropsWithChildren<{
    title: string;
    onClose: () => void;
    saving?: boolean;
}>) {
    const dialog = useRef<HTMLDialogElement>(null);
    const heading = React.useId();
    useEffect(() => {
        const element = dialog.current;
        element?.showModal();
        return () => element?.close();
    }, []);
    return (
        <dialog ref={dialog} className="modal" aria-labelledby={heading}
            onCancel={(event) => { event.preventDefault(); if (!saving) onClose(); }}>
            <div className="panel-head">
                <h2 id={heading}>{title}</h2>
                <Button type="button" variant="ghost" disabled={saving} onClick={onClose}>关闭</Button>
            </div>
            {children}
        </dialog>
    );
}

function Pagination({ page, pages, total, onPage }: {
    page: number; pages: number; total: number; onPage: (value: number) => void;
}) {
    return <div className="toolbar wrap" aria-label="分页">
        <Button type="button" variant="outline" disabled={page <= 1} onClick={() => onPage(page - 1)}>上一页</Button>
        <span>第 {page} / {Math.max(1, pages)} 页 · 共 {total} 条</span>
        <Button type="button" variant="outline" disabled={page >= pages} onClick={() => onPage(page + 1)}>下一页</Button>
    </div>;
}

type Plan = {
    id: number;
    name: string;
    content: string | null;
    group_id: number;
    group?: Choice | null;
    transfer_enable: number;
    speed_limit: number | null;
    upload_mbps: number | null;
    download_mbps: number | null;
    device_limit: number | null;
    daily_quota_bytes: number | null;
    monthly_quota_bytes: number | null;
    connection_limit: number | null;
    validity_days: number | null;
    reset_traffic_method: number | null;
    tags: string[] | null;
    sort: number | null;
    users_count: number;
    active_users_count: number;
    allowed_protocols: string[] | null;
    allowed_node_ids: number[] | null;
};

type PlanOptions = { nodes: (Choice & { type: string })[]; protocols: string[] };
type PlanLookups = PlanOptions & { groups: Choice[] };
const noPlans: Plan[] = [];
const limitFields = [
    ["speed_limit", "总速率 (Mbps)", 100000],
    ["upload_mbps", "上传 (Mbps)", 100000],
    ["download_mbps", "下载 (Mbps)", 100000],
    ["device_limit", "设备数量", 10000],
    ["daily_quota_bytes", "每日配额（字节）", Number.MAX_SAFE_INTEGER],
    ["monthly_quota_bytes", "每月配额（字节）", Number.MAX_SAFE_INTEGER],
    ["connection_limit", "在线连接上限", 100000],
    ["validity_days", "新账号有效期（天）", 36500],
] as const;
type PlanFields = (typeof limitFields)[number][0];
const numberOrNull = (value: string) => value === "" ? null : Number(value);

function PlanEditor({ plan, lookups, request, onClose, onSaved }: {
    plan: Plan | null;
    lookups: PlanLookups;
    request: AdminRequest;
    onClose: () => void;
    onSaved: () => void;
}) {
    const [name, setName] = useState(plan?.name ?? "");
    const [content, setContent] = useState(plan?.content ?? "");
    const [group, setGroup] = useState(plan ? String(plan.group_id) : "");
    const [transfer, setTransfer] = useState(plan ? String(plan.transfer_enable) : "");
    const [limits, setLimits] = useState<Record<PlanFields, string>>({
        speed_limit: String(plan?.speed_limit ?? ""),
        upload_mbps: String(plan?.upload_mbps ?? ""),
        download_mbps: String(plan?.download_mbps ?? ""),
        device_limit: String(plan?.device_limit ?? ""),
        daily_quota_bytes: String(plan?.daily_quota_bytes ?? ""),
        monthly_quota_bytes: String(plan?.monthly_quota_bytes ?? ""),
        connection_limit: String(plan?.connection_limit ?? ""),
        validity_days: String(plan?.validity_days ?? ""),
    });
    const [reset, setReset] = useState(String(plan?.reset_traffic_method ?? ""));
    const [tags, setTags] = useState(plan?.tags?.join(", ") ?? "");
    const [protocols, setProtocols] = useState<string[] | null>(plan?.allowed_protocols ?? null);
    const [nodes, setNodes] = useState<string[] | null>(plan?.allowed_node_ids?.map(String) ?? null);
    const [forceUpdate, setForceUpdate] = useState(false);
    const operation = useOperation();

    function save(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (operation.pending) return;
        if (forceUpdate && !window.confirm("确认将权限组、总量和日月配额、总速率、设备数和连接数同步到现有用户？")) return;
        void operation.run(async () => {
            await post(request, "plan/save", {
                ...(plan ? { id: plan.id } : {}),
                name: name.trim(),
                content,
                group_id: Number(group),
                transfer_enable: Number(transfer),
                ...Object.fromEntries(limitFields.map(([key]) => [key, numberOrNull(limits[key])])),
                reset_traffic_method: numberOrNull(reset),
                tags: tags.split(/[,，]/u).map((tag) => tag.trim()).filter(Boolean),
                force_update: forceUpdate,
                allowed_protocols: protocols,
                allowed_node_ids: nodes?.map(Number) ?? null,
            });
            onSaved();
        }, "访问策略已保存。");
    }

    const selected = (options: HTMLCollectionOf<HTMLOptionElement>) => Array.from(options, (option) => option.value);
    return <Modal title={plan ? `编辑访问策略 #${plan.id}` : "新建访问策略"} onClose={onClose} saving={operation.pending}>
        <form onSubmit={save}>
            <Feedback error={operation.error} />
            <fieldset className="form-fields" disabled={operation.pending}>
                <div className="form-grid">
                    <label>名称<input required maxLength={255} value={name} onChange={(e) => setName(e.target.value)} /></label>
                    <label>节点权限组<select required value={group} onChange={(e) => setGroup(e.target.value)}>
                        <option value="">请选择权限组</option>
                        {lookups.groups.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
                    </select></label>
                    <label>流量 (GiB)<input required type="number" min={1} max={8388607} value={transfer} onChange={(e) => setTransfer(e.target.value)} /></label>
                    {limitFields.map(([key, label, max]) => <label key={key}>{label}
                        <input type="number" min={key === "validity_days" ? 1 : 0} max={max} value={limits[key]} onChange={(e) => setLimits({ ...limits, [key]: e.target.value })} />
                    </label>)}
                    <label>流量重置<select value={reset} onChange={(e) => setReset(e.target.value)}>
                        {resetMethods.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                    </select></label>
                    <label>标签（逗号分隔）<input value={tags} onChange={(e) => setTags(e.target.value)} /></label>
                </div>
                <p className="muted">日/月配额、连接上限和有效期作为账号默认值。管理员可逐账号调整。</p>
                <label>访问策略说明<textarea rows={4} maxLength={16000} value={content} onChange={(e) => setContent(e.target.value)} /></label>
                <fieldset>
                    <legend>协议和节点限制</legend>
                    <label className="check"><input type="checkbox" checked={protocols !== null}
                        onChange={(e) => setProtocols(e.target.checked ? [] : null)} />限制协议</label>
                    {protocols !== null && <label>允许协议（多选，留空则不允许任何协议）
                        <select multiple size={5} value={protocols} onChange={(e) => setProtocols(selected(e.target.selectedOptions))}>
                            {lookups.protocols.map((item) => <option key={item} value={item}>{item}</option>)}
                        </select>
                    </label>}
                    <label className="check"><input type="checkbox" checked={nodes !== null}
                        onChange={(e) => setNodes(e.target.checked ? [] : null)} />限制节点</label>
                    {nodes !== null && <label>允许节点（多选，留空则不允许任何节点）
                        <select multiple size={5} value={nodes} onChange={(e) => setNodes(selected(e.target.selectedOptions))}>
                            {lookups.nodes.map((item) => <option key={item.id} value={item.id}>{item.name} · {item.type}</option>)}
                        </select>
                    </label>}
                </fieldset>
                {plan && <label className="check"><input type="checkbox" checked={forceUpdate} onChange={(e) => setForceUpdate(e.target.checked)} />将默认配额、权限组和基础限制同步到现有用户</label>}
                <div className="modal-actions">
                    <Button type="submit" disabled={operation.pending}>{operation.pending ? "正在保存…" : "保存访问策略"}</Button>
                </div>
            </fieldset>
        </form>
    </Modal>;
}

export function PlansPage({ request }: PageProps) {
    const planList = useResource<Plan[]>(request, "plan/fetch");
    const groups = useResource<Choice[]>(request, "server/group/fetch");
    const options = useResource<PlanOptions>(request, "vasmax/options");
    const operation = useOperation();
    const plans = planList.data ?? noPlans;
    const lookups = options.data && groups.data ? { ...options.data, groups: groups.data } : null;
    const [search, setSearch] = useState("");
    const [sort, setSort] = useState<"rank" | "name" | "quota" | "users">("rank");
    const [descending, setDescending] = useState(false);
    const [page, setPage] = useState(1);
    const [editing, setEditing] = useState<Plan | null | undefined>(undefined);

    function refresh() {
        planList.refresh();
        groups.refresh();
        options.refresh();
    }

    const term = search.trim().toLowerCase();
    const filtered = useMemo(() => plans.filter((plan) => (
        (!term || `${plan.id} ${plan.name} ${plan.group?.name ?? ""}`.toLowerCase().includes(term))
    )).sort((a, b) => {
        const rank = sort === "name" ? a.name.localeCompare(b.name, "zh-CN")
            : sort === "quota" ? Number(a.transfer_enable) - Number(b.transfer_enable)
            : sort === "users" ? a.users_count - b.users_count : (a.sort ?? 0) - (b.sort ?? 0);
        return (rank || a.id - b.id) * (descending ? -1 : 1);
    }), [plans, term, sort, descending]);
    const pages = Math.max(1, Math.ceil(filtered.length / pageSize));
    const current = Math.min(page, pages);

    function archive(id: number) {
        void operation.run(async () => {
            await post(request, "plan/drop", { id });
            planList.refresh();
        }, "访问策略已归档。");
    }

    return <>
        <section className="panel">
            <div className="panel-head">
                <h2>访问策略列表</h2>
                <Button type="button" disabled={!lookups || operation.pending || planList.loading} onClick={() => setEditing(null)}>新建访问策略</Button>
            </div>
            <div className="toolbar wrap">
                <input aria-label="搜索访问策略" placeholder="名称、ID 或权限组" value={search}
                    onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
                <select aria-label="排序字段" value={sort} onChange={(e) => { setSort(e.target.value as typeof sort); setPage(1); }}>
                    <option value="rank">展示顺序</option><option value="name">名称</option>
                    <option value="quota">流量</option><option value="users">用户数量</option>
                </select>
                <Button type="button" variant="outline" onClick={() => { setDescending(!descending); setPage(1); }}>{descending ? "降序" : "升序"}</Button>
                <Button type="button" variant="outline" disabled={planList.loading || operation.pending} onClick={refresh}>刷新</Button>
            </div>
            <Feedback error={operation.error} message={operation.message} />
            {(groups.error || options.error) && <Feedback error={`无法加载权限组或协议选项。${groups.error ?? options.error}`} />}
            <Result {...planList} retry={planList.refresh} empty={!filtered.length ? "没有匹配的访问策略" : undefined}>
                <ResponsiveTable label="访问策略列表"><table>
                    <thead><tr><th scope="col">访问策略</th><th scope="col">节点组</th>
                        <th scope="col">流量 / 速率 / 设备</th><th scope="col">用户</th><th scope="col">操作</th></tr></thead>
                    <tbody>{filtered.slice((current - 1) * pageSize, current * pageSize).map((plan) => {
                        return <tr key={plan.id}>
                            <td><strong>{plan.name}</strong>#{plan.id}</td>
                            <td>{plan.group?.name ?? `#${plan.group_id}`}</td>
                            <td>{plan.transfer_enable} GiB · {plan.speed_limit || "不限"}{plan.speed_limit ? " Mbps" : ""} · {plan.device_limit || "设备不限"}</td>
                            <td>{plan.active_users_count} 有效 / {plan.users_count} 总数</td>
                            <td><div className="inline-actions">
                                <Button type="button" variant="ghost" disabled={!lookups || operation.pending || planList.loading} onClick={() => setEditing(plan)}>编辑</Button>
                                <Button type="button" variant="destructive" disabled={operation.pending || plan.users_count > 0}
                                    onClick={() => {
                                        if (window.confirm(`确认归档访问策略“${plan.name}”？仍分配给用户的策略无法归档。`))
                                            archive(plan.id);
                                    }}>归档</Button>
                            </div></td>
                        </tr>;
                    })}</tbody>
                </table></ResponsiveTable>
                <Pagination page={current} pages={pages} total={filtered.length} onPage={setPage} />
            </Result>
        </section>
        {editing !== undefined && lookups && <PlanEditor plan={editing} lookups={lookups} request={request}
            onClose={() => setEditing(undefined)} onSaved={() => {
                setEditing(undefined);
                operation.announce("访问策略已保存。");
                planList.refresh();
            }} />}
    </>;
}
