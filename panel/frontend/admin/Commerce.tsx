import React, { useEffect, useRef, useState } from "react";
import { Button } from "./components/ui/button";

type AdminRequest = (path: string, init?: RequestInit) => Promise<any>;
type PageProps = { request: AdminRequest };
type Choice = { id: number; name: string };

const pageSize = 20;
const periods = [
    ["monthly", "month_price", "月付 · 30 天"],
    ["quarterly", "quarter_price", "季付 · 90 天"],
    ["half_yearly", "half_year_price", "半年付 · 180 天"],
    ["yearly", "year_price", "年付 · 365 天"],
    ["two_yearly", "two_year_price", "两年付 · 730 天"],
    ["three_yearly", "three_year_price", "三年付 · 1095 天"],
    ["onetime", "onetime_price", "一次性"],
    ["reset_traffic", "reset_price", "流量重置"],
] as const;
const orderStatus: Record<string, string> = {
    0: "待支付", 1: "开通中", 2: "已取消", 3: "已完成", 4: "已折抵",
};
const paymentStatus: Record<string, string> = {
    paid: "已支付", pending: "待支付", cancelled: "已取消", unknown: "未知",
};
const actionLabel: Record<string, string> = {
    "order.assign": "创建待支付订单", "order.cancel": "取消订单",
    "order.update": "更新订单", "order.paid": "历史人工标记",
};
const resetMethods = [
    ["", "跟随系统设置"], ["0", "每月 1 日"], ["1", "按月重置"],
    ["2", "不重置"], ["3", "每年 1 月 1 日"], ["4", "按年重置"],
];

function post(request: AdminRequest, path: string, data: object, signal?: AbortSignal) {
    return request(path, { method: "POST", body: JSON.stringify(data), signal });
}

function time(value: number | string | null | undefined) {
    if (!value) return "—";
    const date = new Date(/^\d+$/.test(String(value)) ? Number(value) * 1000 : String(value));
    return Number.isNaN(date.getTime()) ? "—" : date.toLocaleString("zh-CN");
}

function money(minor: number | string | null | undefined) {
    return minor == null ? "—" : (Number(minor) / 100).toFixed(2);
}

function periodLabel(value: string) {
    return periods.find(([key, legacy]) => value === key || value === legacy)?.[2] ?? value;
}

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
    capacity_limit: number | null;
    reset_traffic_method: number | null;
    tags: string[] | null;
    sort: number | null;
    show: boolean;
    sell: boolean;
    renew: boolean;
    users_count: number;
    active_users_count: number;
    orders_count: number;
    prices: Record<string, number | string | null> | null;
    allowed_protocols: string[] | null;
    allowed_node_ids: number[] | null;
};

type PlanLookups = { groups: Choice[]; nodes: (Choice & { type: string })[]; protocols: string[] };
const limitFields = [
    ["speed_limit", "总速率 (Mbps)", 100000],
    ["upload_mbps", "上传 (Mbps)", 100000],
    ["download_mbps", "下载 (Mbps)", 100000],
    ["device_limit", "设备数量", 10000],
    ["capacity_limit", "套餐人数上限", 2147483647],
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
        capacity_limit: String(plan?.capacity_limit ?? ""),
    });
    const [reset, setReset] = useState(String(plan?.reset_traffic_method ?? ""));
    const [tags, setTags] = useState(plan?.tags?.join(", ") ?? "");
    const [prices, setPrices] = useState<Record<string, string>>(
        () => Object.fromEntries(periods.map(([key]) => [key, String(plan?.prices?.[key] ?? "")])),
    );
    const [protocols, setProtocols] = useState<string[] | null>(plan?.allowed_protocols ?? null);
    const [nodes, setNodes] = useState<string[] | null>(plan?.allowed_node_ids?.map(String) ?? null);
    const [show, setShow] = useState(plan?.show ?? false);
    const [sell, setSell] = useState(plan?.sell ?? false);
    const [renew, setRenew] = useState(plan?.renew ?? false);
    const [forceUpdate, setForceUpdate] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");

    async function save(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (saving) return;
        if (forceUpdate && !window.confirm("确认更新使用该套餐的用户权限组、流量和基础限速？")) return;
        setSaving(true);
        setError("");
        try {
            await post(request, "plan/save", {
                ...(plan ? { id: plan.id } : {}),
                name: name.trim(),
                content,
                group_id: Number(group),
                transfer_enable: Number(transfer),
                ...Object.fromEntries(limitFields.map(([key]) => [key, numberOrNull(limits[key])])),
                reset_traffic_method: numberOrNull(reset),
                prices: Object.fromEntries(periods.map(([key]) => [key, numberOrNull(prices[key])])),
                tags: tags.split(/[,，]/u).map((tag) => tag.trim()).filter(Boolean),
                show, sell, renew, force_update: forceUpdate,
                allowed_protocols: protocols,
                allowed_node_ids: nodes?.map(Number) ?? null,
            });
            onSaved();
        } catch (err) {
            setError((err as Error).message);
        } finally {
            setSaving(false);
        }
    }

    const selected = (options: HTMLCollectionOf<HTMLOptionElement>) => Array.from(options, (option) => option.value);
    return <Modal title={plan ? `编辑套餐 #${plan.id}` : "新建套餐"} onClose={onClose} saving={saving}>
        <form onSubmit={save}>
            {error && <p className="alert error" role="alert">{error}</p>}
            <div className="form-grid">
                <label>名称<input required maxLength={255} value={name} onChange={(e) => setName(e.target.value)} /></label>
                <label>节点权限组<select required value={group} onChange={(e) => setGroup(e.target.value)}>
                    <option value="">请选择权限组</option>
                    {lookups.groups.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
                </select></label>
                <label>流量 (GiB)<input required type="number" min={1} max={8388607} value={transfer} onChange={(e) => setTransfer(e.target.value)} /></label>
                {limitFields.map(([key, label, max]) => <label key={key}>{label}
                    <input type="number" min={0} max={max} value={limits[key]} onChange={(e) => setLimits({ ...limits, [key]: e.target.value })} />
                </label>)}
                <label>流量重置<select value={reset} onChange={(e) => setReset(e.target.value)}>
                    {resetMethods.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </select></label>
                <label>标签（逗号分隔）<input value={tags} onChange={(e) => setTags(e.target.value)} /></label>
            </div>
            <label>套餐说明<textarea rows={4} maxLength={16000} value={content} onChange={(e) => setContent(e.target.value)} /></label>
            <fieldset>
                <legend>价格（站点货币）</legend>
                <div className="form-grid">
                    {periods.map(([key, , label]) => <label key={key}>{label}
                        <input type="number" min="0" max="21474836.47" step="0.01" value={prices[key]}
                            onChange={(e) => setPrices({ ...prices, [key]: e.target.value })} />
                    </label>)}
                </div>
            </fieldset>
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
            <div className="toolbar wrap">
                <label className="check"><input type="checkbox" checked={show} onChange={(e) => setShow(e.target.checked)} />上架展示</label>
                <label className="check"><input type="checkbox" checked={sell} onChange={(e) => setSell(e.target.checked)} />允许购买</label>
                <label className="check"><input type="checkbox" checked={renew} onChange={(e) => setRenew(e.target.checked)} />允许续费</label>
            </div>
            {plan && <label className="check"><input type="checkbox" checked={forceUpdate} onChange={(e) => setForceUpdate(e.target.checked)} />更新现有用户的流量、权限组和基础限制</label>}
            <div className="modal-actions">
                <Button type="submit" disabled={saving}>{saving ? "正在保存…" : "保存套餐"}</Button>
            </div>
        </form>
    </Modal>;
}

export function PlansPage({ request }: PageProps) {
    const [plans, setPlans] = useState<Plan[]>([]);
    const [lookups, setLookups] = useState<PlanLookups | null>(null);
    const [search, setSearch] = useState("");
    const [status, setStatus] = useState("");
    const [sort, setSort] = useState<"rank" | "name" | "quota" | "users">("rank");
    const [descending, setDescending] = useState(false);
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [editing, setEditing] = useState<Plan | null | undefined>(undefined);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [message, setMessage] = useState("");

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        setError("");
        void request("plan/fetch", { signal: controller.signal }).then((data: Plan[]) => {
            if (!controller.signal.aborted) setPlans(data);
        }).catch((err: Error) => {
            if (!controller.signal.aborted) { setPlans([]); setError(err.message); }
        }).finally(() => {
            if (!controller.signal.aborted) setLoading(false);
        });
        return () => controller.abort();
    }, [request, revision]);

    useEffect(() => {
        const controller = new AbortController();
        void Promise.all([
            request("server/group/fetch", { signal: controller.signal }),
            request("vasmax/options", { signal: controller.signal }),
        ]).then(([groups, { nodes, protocols }]) => {
            if (!controller.signal.aborted) setLookups({ groups, nodes, protocols });
        }).catch((err: Error) => {
            if (!controller.signal.aborted) { setLookups(null); setError(err.message); }
        });
        return () => controller.abort();
    }, [request, revision]);

    const term = search.trim().toLowerCase();
    const filtered = plans.filter((plan) => (
        (!status || plan.show === (status === "shown"))
        && (!term || `${plan.id} ${plan.name} ${plan.group?.name ?? ""}`.toLowerCase().includes(term))
    )).sort((a, b) => {
        const rank = sort === "name" ? a.name.localeCompare(b.name, "zh-CN")
            : sort === "quota" ? Number(a.transfer_enable) - Number(b.transfer_enable)
            : sort === "users" ? a.users_count - b.users_count : (a.sort ?? 0) - (b.sort ?? 0);
        return (rank || a.id - b.id) * (descending ? -1 : 1);
    });
    const pages = Math.max(1, Math.ceil(filtered.length / pageSize));
    const current = Math.min(page, pages);

    async function mutate(path: string, payload: object, feedback: string) {
        if (busy) return;
        setBusy(true);
        setError("");
        setMessage("");
        try {
            await post(request, path, payload);
            setMessage(feedback);
            setRevision((value) => value + 1);
        } catch (err) {
            setError((err as Error).message);
        } finally {
            setBusy(false);
        }
    }

    return <>
        <section className="panel">
            <div className="panel-head">
                <h2>套餐列表</h2>
                <Button type="button" disabled={!lookups || busy} onClick={() => setEditing(null)}>新建套餐</Button>
            </div>
            <div className="toolbar wrap">
                <input aria-label="搜索套餐" placeholder="名称、ID 或权限组" value={search}
                    onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
                <select aria-label="上架状态" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
                    <option value="">全部上架状态</option><option value="shown">已上架</option><option value="hidden">已下架</option>
                </select>
                <select aria-label="排序字段" value={sort} onChange={(e) => { setSort(e.target.value as typeof sort); setPage(1); }}>
                    <option value="rank">展示顺序</option><option value="name">名称</option>
                    <option value="quota">流量</option><option value="users">用户数量</option>
                </select>
                <Button type="button" variant="outline" onClick={() => { setDescending(!descending); setPage(1); }}>{descending ? "降序" : "升序"}</Button>
                <Button type="button" variant="outline" disabled={loading} onClick={() => setRevision((value) => value + 1)}>刷新</Button>
            </div>
            {error && <p className="alert error" role="alert">{error}</p>}
            {message && <p className="alert success" role="status">{message}</p>}
            {loading ? <p role="status">正在读取套餐…</p>
                : !filtered.length ? <p className="empty">没有匹配的套餐</p>
                : <div className="table-wrap"><table>
                    <thead><tr><th scope="col">套餐</th><th scope="col">节点组</th><th scope="col">周期与价格</th>
                        <th scope="col">流量 / 速率 / 设备</th><th scope="col">用户 / 订单</th><th scope="col">状态</th><th scope="col">操作</th></tr></thead>
                    <tbody>{filtered.slice((current - 1) * pageSize, current * pageSize).map((plan) => {
                        const enabledPrices = periods.filter(([key]) => Number(plan.prices?.[key]) > 0);
                        return <tr key={plan.id}>
                            <td><strong>{plan.name}</strong>#{plan.id}</td>
                            <td>{plan.group?.name ?? `#${plan.group_id}`}</td>
                            <td>{enabledPrices.length ? enabledPrices.map(([key, , label]) =>
                                <div key={key}>{label} · {Number(plan.prices?.[key]).toFixed(2)}</div>) : "未配置价格"}</td>
                            <td>{plan.transfer_enable} GiB · {plan.speed_limit || "不限"}{plan.speed_limit ? " Mbps" : ""} · {plan.device_limit || "不限"}</td>
                            <td>{plan.active_users_count} 有效 / {plan.users_count} 总数 · {plan.orders_count} 订单</td>
                            <td>{plan.show ? "已上架" : "已下架"} · {plan.sell ? "可购买" : "暂停购买"} · {plan.renew ? "可续费" : "暂停续费"}</td>
                            <td><div className="inline-actions">
                                <Button type="button" variant="ghost" disabled={!lookups || busy} onClick={() => setEditing(plan)}>编辑</Button>
                                <Button type="button" variant="outline" disabled={busy} onClick={() => {
                                    const action = plan.show ? "下架" : "上架";
                                    if (window.confirm(`确认${action}套餐“${plan.name}”？`)) void mutate("plan/update", { id: plan.id, show: !plan.show }, `套餐已${action}。`);
                                }}>{plan.show ? "下架" : "上架"}</Button>
                                <Button type="button" variant="destructive" disabled={busy || plan.users_count > 0 || plan.orders_count > 0}
                                    onClick={() => {
                                        if (window.confirm(`确认归档套餐“${plan.name}”？关联订单、用户或礼品卡的套餐无法归档。`))
                                            void mutate("plan/drop", { id: plan.id }, "套餐已归档。");
                                    }}>归档</Button>
                            </div></td>
                        </tr>;
                    })}</tbody>
                </table></div>}
            {!loading && filtered.length > 0 && <Pagination page={current} pages={pages} total={filtered.length} onPage={setPage} />}
        </section>
        {editing !== undefined && lookups && <PlanEditor plan={editing} lookups={lookups} request={request}
            onClose={() => setEditing(undefined)} onSaved={() => {
                setEditing(undefined);
                setMessage("套餐已保存。");
                setRevision((value) => value + 1);
            }} />}
    </>;
}

type FamilyUser = { id: number; username: string | null; email: string | null };
type Order = {
    id: number;
    trade_no: string;
    user_id: number;
    user: FamilyUser | null;
    plan_id: number;
    plan: Choice | null;
    period: string;
    status: number;
    payment_status: string;
    payment_id: number | null;
    payment: (Choice & { payment: string }) | null;
    type: number;
    total_amount: number;
    handling_amount: number | null;
    balance_amount: number | null;
    refund_amount: number | null;
    callback_no?: string | null;
    paid_at: number | null;
    created_at: number;
    commission_status?: number | null;
    commission_balance?: number | null;
    admin_operations?: { id: number; action: string; admin_id: number; created_at: number }[];
};
type OrderPage = { items: Order[]; current_page: number; last_page: number; total: number };
const orderTypes: Record<string, string> = { 1: "新购", 2: "续费", 3: "升级", 4: "流量重置" };
const commissions: Record<string, string> = { 0: "待确认", 1: "发放中", 2: "有效", 3: "无效" };
const orderOwner = (order: Order) => order.user?.username || order.user?.email || `#${order.user_id}`;

function OrderDetails({ id, request, actionError, onClose, onCancel, busy }: {
    id: number; request: AdminRequest; actionError: string;
    onClose: () => void; onCancel: (order: Order) => void; busy: boolean;
}) {
    const [order, setOrder] = useState<Order | null>(null);
    const [error, setError] = useState("");
    useEffect(() => {
        const controller = new AbortController();
        setOrder(null);
        setError("");
        void post(request, "order/detail", { id }, controller.signal).then((result: Order) => {
            if (!controller.signal.aborted) setOrder(result);
        }).catch((err: Error) => { if (!controller.signal.aborted) setError(err.message); });
        return () => controller.abort();
    }, [id, request]);

    return <Modal title={order ? `订单 ${order.trade_no}` : `订单 #${id}`} onClose={onClose} saving={busy}>
        {actionError && <p className="alert error" role="alert">{actionError}</p>}
        {error ? <p className="alert error" role="alert">{error}</p> : !order ? <p role="status">正在读取订单…</p> : <>
            <div className="form-grid">
                <dl><dt>用户</dt><dd>{orderOwner(order)} (#{order.user_id})</dd></dl>
                <dl><dt>套餐 / 类型</dt><dd>{order.plan?.name ?? `#${order.plan_id}`} · {periodLabel(order.period)} · {orderTypes[order.type] ?? "未知"}</dd></dl>
                <dl><dt>订单 / 支付状态</dt><dd>{orderStatus[order.status] ?? "未知"} / {paymentStatus[order.payment_status] ?? "未知"}</dd></dl>
                <dl><dt>支付渠道</dt><dd>{order.payment?.name ?? (order.payment_id ? `#${order.payment_id}` : "—")}</dd></dl>
                <dl><dt>创建时间</dt><dd>{time(order.created_at)}</dd></dl>
                <dl><dt>支付时间</dt><dd>{time(order.paid_at)}</dd></dl>
                <dl><dt>订单金额</dt><dd>{money(order.total_amount)}</dd></dl>
                <dl><dt>手续费 / 余额 / 退款</dt><dd>{money(order.handling_amount)} / {money(order.balance_amount)} / {money(order.refund_amount)}</dd></dl>
                {order.callback_no && <dl><dt>支付回调编号</dt><dd>{order.callback_no}</dd></dl>}
                {Number(order.commission_balance) > 0 && <dl><dt>佣金</dt><dd>
                    {money(order.commission_balance)} · {commissions[String(order.commission_status)] ?? "未知"}
                </dd></dl>}
            </div>
            <h3>管理员操作记录</h3>
            {order.admin_operations?.length ? <div className="table-wrap"><table>
                <thead><tr><th scope="col">时间</th><th scope="col">操作</th><th scope="col">管理员 ID</th></tr></thead>
                <tbody>{order.admin_operations.map((entry) => <tr key={entry.id}>
                    <td>{time(entry.created_at)}</td><td>{actionLabel[entry.action] ?? entry.action}</td><td>{entry.admin_id}</td>
                </tr>)}</tbody>
            </table></div> : <p className="empty">暂无已关联的操作记录</p>}
            {order.status === 0 && <div className="modal-actions">
                <Button type="button" variant="destructive" disabled={busy} onClick={() => onCancel(order)}>取消订单</Button>
            </div>}
        </>}
    </Modal>;
}

function AssignOrder({ request, onClose, onSaved }: {
    request: AdminRequest; onClose: () => void; onSaved: (trade: string) => void;
}) {
    const [plans, setPlans] = useState<Plan[]>([]);
    const [user, setUser] = useState("");
    const [plan, setPlan] = useState("");
    const [period, setPeriod] = useState("");
    const [error, setError] = useState("");
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    useEffect(() => {
        const controller = new AbortController();
        void request("plan/fetch", { signal: controller.signal }).then((data: Plan[]) => {
            if (!controller.signal.aborted) setPlans(data);
        }).catch((err: Error) => {
            if (!controller.signal.aborted) setError(err.message);
        }).finally(() => { if (!controller.signal.aborted) setLoading(false); });
        return () => controller.abort();
    }, [request]);

    const available = plans.find((item) => String(item.id) === plan);
    const availablePeriods = periods.filter(([key]) => Number(available?.prices?.[key]) > 0);
    const key = periods.find(([, legacy]) => legacy === period)?.[0];
    const amount = key ? Math.round(Number(available?.prices?.[key]) * 100) : 0;
    async function assign(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (saving || !Number.isSafeInteger(amount) || amount <= 0 || !user || !plan || !period) return;
        if (!window.confirm(`为用户 #${user} 创建金额为 ${money(amount)} 的待支付订单？`)) return;
        setSaving(true);
        setError("");
        try {
            const trade = await post(request, "order/assign", {
                user_id: Number(user), plan_id: Number(plan), period, total_amount: amount,
            });
            onSaved(trade);
        } catch (err) {
            setError((err as Error).message);
        } finally {
            setSaving(false);
        }
    }

    return <Modal title="创建待支付订单" onClose={onClose} saving={saving}>
        {error && <p className="alert error" role="alert">{error}</p>}
        {loading ? <p role="status">正在读取套餐…</p> : !plans.length ? <p className="empty">暂无套餐</p> :
            <form onSubmit={assign}>
                <label>用户 ID<input required type="number" min={1} step={1} value={user} onChange={(e) => setUser(e.target.value)} /></label>
                <label>套餐<select required value={plan} onChange={(e) => { setPlan(e.target.value); setPeriod(""); }}>
                    <option value="">请选择</option>{plans.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
                </select></label>
                <label>周期<select required value={period} onChange={(e) => setPeriod(e.target.value)}>
                    <option value="">{available && !availablePeriods.length ? "该套餐没有可用价格" : "请选择"}</option>
                    {availablePeriods.map(([, legacy, label]) => <option key={legacy} value={legacy}>{label}</option>)}
                </select></label>
                {amount > 0 && <p>订单金额 {money(amount)}（站点货币）</p>}
                <div className="modal-actions">
                    <Button type="submit" disabled={saving || !user || !period || amount <= 0}>{saving ? "正在创建…" : "创建待支付订单"}</Button>
                </div>
            </form>}
    </Modal>;
}

export function OrdersPage({ request, canAssign = false }: PageProps & { canAssign?: boolean }) {
    const [result, setResult] = useState<OrderPage | null>(null);
    const [search, setSearch] = useState("");
    const [query, setQuery] = useState("");
    const [status, setStatus] = useState("");
    const [payment, setPayment] = useState("");
    const [sort, setSort] = useState("created_at");
    const [descending, setDescending] = useState(true);
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [selected, setSelected] = useState<number | null>(null);
    const [assigning, setAssigning] = useState(false);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [message, setMessage] = useState("");

    useEffect(() => {
        const controller = new AbortController();
        const params = new URLSearchParams({
            include_meta: "1", current: String(page), pageSize: String(pageSize),
            "sort[0][id]": sort, "sort[0][desc]": descending ? "1" : "0",
        });
        if (query) params.set("q", query);
        if (status !== "") params.set("status", status);
        if (payment) params.set("payment_status", payment);
        setLoading(true);
        setError("");
        void request(`order/fetch?${params}`, { signal: controller.signal }).then((data: OrderPage) => {
            if (!controller.signal.aborted) {
                if (page > data.last_page) { setPage(Math.max(1, data.last_page)); return; }
                setResult(data);
            }
        }).catch((err: Error) => {
            if (!controller.signal.aborted) { setResult(null); setError(err.message); }
        }).finally(() => {
            if (!controller.signal.aborted) setLoading(false);
        });
        return () => controller.abort();
    }, [request, page, query, status, payment, sort, descending, revision]);

    async function cancel(order: Order) {
        if (busy || !window.confirm(`确认取消待支付订单 ${order.trade_no}？`)) return;
        setBusy(true);
        setError("");
        setMessage("");
        try {
            await post(request, "order/cancel", { trade_no: order.trade_no });
            setSelected(null);
            setMessage("订单已取消。");
            setRevision((value) => value + 1);
        } catch (err) {
            setError((err as Error).message);
        } finally {
            setBusy(false);
        }
    }

    return <>
        <section className="panel">
            <div className="panel-head">
                <h2>订单列表</h2>
                {canAssign && <Button type="button" onClick={() => setAssigning(true)}>创建待支付订单</Button>}
            </div>
            <form className="toolbar wrap" onSubmit={(event) => {
                event.preventDefault(); setQuery(search.trim()); setPage(1);
            }}>
                <input aria-label="搜索订单" placeholder="订单号、用户名或邮箱" maxLength={100}
                    value={search} onChange={(e) => setSearch(e.target.value)} />
                <Button type="submit" variant="outline">搜索</Button>
                <select aria-label="订单状态" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
                    <option value="">所有订单状态</option>
                    {Object.entries(orderStatus).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </select>
                <select aria-label="支付状态" value={payment} onChange={(e) => { setPayment(e.target.value); setPage(1); }}>
                    <option value="">所有支付状态</option>
                    {Object.entries(paymentStatus).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </select>
                <select aria-label="排序字段" value={sort} onChange={(e) => { setSort(e.target.value); setPage(1); }}>
                    <option value="created_at">创建时间</option><option value="paid_at">支付时间</option>
                    <option value="total_amount">金额</option><option value="status">订单状态</option>
                </select>
                <Button type="button" variant="outline" onClick={() => { setDescending(!descending); setPage(1); }}>{descending ? "降序" : "升序"}</Button>
                <Button type="button" variant="outline" disabled={loading} onClick={() => setRevision((value) => value + 1)}>刷新</Button>
            </form>
            {error && <p className="alert error" role="alert">{error}</p>}
            {message && <p className="alert success" role="status">{message}</p>}
            {loading ? <p role="status">正在读取订单…</p> : !result?.items.length ? <p className="empty">没有匹配的订单</p> :
                <div className="table-wrap"><table>
                    <thead><tr><th scope="col">订单号</th><th scope="col">用户</th><th scope="col">套餐</th><th scope="col">订单 / 支付状态</th>
                        <th scope="col">创建时间</th><th scope="col">支付时间</th><th scope="col">金额</th><th scope="col">操作</th></tr></thead>
                    <tbody>{result.items.map((order) => <tr key={order.id}>
                        <td><strong>{order.trade_no}</strong></td><td>{orderOwner(order)}</td>
                        <td>{order.plan?.name ?? `#${order.plan_id}`}</td>
                        <td>{orderStatus[order.status] ?? "未知"} / {paymentStatus[order.payment_status] ?? "未知"}</td>
                        <td>{time(order.created_at)}</td><td>{time(order.paid_at)}</td><td>{money(order.total_amount)}</td>
                        <td><div className="inline-actions">
                            <Button type="button" variant="ghost" onClick={() => setSelected(order.id)}>详情</Button>
                            {order.status === 0 && <Button type="button" variant="destructive" disabled={busy} onClick={() => void cancel(order)}>取消订单</Button>}
                        </div></td>
                    </tr>)}</tbody>
                </table></div>}
            {!loading && result && <Pagination page={result.current_page} pages={result.last_page} total={result.total} onPage={setPage} />}
        </section>
        {selected !== null && <OrderDetails id={selected} request={request} busy={busy} actionError={error}
            onCancel={(order) => void cancel(order)} onClose={() => { setSelected(null); setError(""); }} />}
        {assigning && <AssignOrder request={request} onClose={() => setAssigning(false)} onSaved={(trade) => {
            setAssigning(false);
            setMessage(`已创建待支付订单 ${trade}。`);
            setRevision((value) => value + 1);
        }} />}
    </>;
}
