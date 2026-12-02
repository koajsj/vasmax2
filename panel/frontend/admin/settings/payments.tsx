import { useState, type FormEvent } from "react";
import { Button } from "../components/ui/button";
import {
    configuredValue,
    Feedback,
    Field,
    Pagination,
    post,
    Result,
    useOperation,
    useResource,
    type Props,
    type ConfigField,
} from "./controls";
import { PaymentCallbacks, PaymentTransactions } from "./payment-activity";

export type Payment = {
    id: number;
    payment: string;
    name: string;
    icon: string | null;
    enable: boolean | number;
    sort: number;
    notify_domain: string | null;
    notify_url: string | null;
    notify_ready?: boolean;
    runtime_available: boolean;
    handling_fee_fixed: number;
    handling_fee_percent: number;
};

function PaymentEditor({
    request,
    channel,
    methods,
    close,
    saved,
}: Props & {
    channel: Payment | null;
    methods: string[];
    close: () => void;
    saved: () => void;
}) {
    const [payment, setPayment] = useState(channel?.payment ?? methods[0] ?? "");
    const [name, setName] = useState(channel?.name ?? "");
    const [icon, setIcon] = useState(channel?.icon ?? "");
    const [origin, setOrigin] = useState(channel?.notify_domain ?? "");
    const [fixed, setFixed] = useState(String(channel?.handling_fee_fixed ?? 0));
    const [percent, setPercent] = useState(String(channel?.handling_fee_percent ?? 0));
    const [values, setValues] = useState<Record<string, string>>({});
    const operation = useOperation();
    const schema = useResource<Record<string, ConfigField>>(
        request,
        payment ? "payment/getPaymentForm" : null,
        payment ? JSON.stringify({ payment, id: channel?.id ?? null }) : undefined,
    );

    function save(event: FormEvent) {
        event.preventDefault();
        if (
            !schema.data ||
            !window.confirm(channel ? "保存此支付渠道配置？" : "创建支付渠道？创建后需要单独启用。")
        )
            return;
        void operation.run(async () => {
            const config = Object.fromEntries(
                Object.entries(values).flatMap(([id, text]) => {
                    const field = schema.data?.[id];
                    return field && text !== "" ? [[id, configuredValue(text, field)]] : [];
                }),
            );
            await post(request, "payment/save", {
                id: channel?.id,
                name: name.trim(),
                icon: icon.trim() || null,
                payment,
                config,
                notify_domain: origin.trim() || null,
                handling_fee_fixed: Number(fixed),
                handling_fee_percent: Number(percent),
            });
            setValues({});
            saved();
        }, "渠道已保存。");
    }

    return (
        <section className="panel settings-editor" aria-label={channel ? "编辑支付渠道" : "新增支付渠道"}>
            <div className="panel-head">
                <h2>{channel ? `编辑渠道 #${channel.id}` : "新增支付渠道"}</h2>
                <Button type="button" variant="ghost" disabled={operation.pending} onClick={close}>
                    关闭
                </Button>
            </div>
            <Feedback error={operation.error} />
            <form onSubmit={save}>
                <fieldset disabled={operation.pending}>
                    <div className="form-grid">
                        <label>
                            渠道名称{" "}
                            <input
                                required
                                maxLength={255}
                                value={name}
                                onChange={(e) => setName(e.target.value)}
                            />
                        </label>
                        <label>
                            支付方式{" "}
                            <select
                                value={payment}
                                disabled={!!channel}
                                required
                                onChange={(e) => {
                                    setPayment(e.target.value);
                                    setValues({});
                                }}
                            >
                                {channel ? (
                                    <option value={channel.payment}>{channel.payment}</option>
                                ) : (
                                    methods.map((method) => <option key={method}>{method}</option>)
                                )}
                            </select>
                        </label>
                        <label>
                            回调基地址{" "}
                            <input
                                type="url"
                                maxLength={128}
                                value={origin}
                                placeholder="留空使用站点地址"
                                onChange={(e) => setOrigin(e.target.value)}
                            />
                        </label>
                        <label>
                            渠道图标地址{" "}
                            <input maxLength={255} value={icon} onChange={(e) => setIcon(e.target.value)} />
                        </label>
                        <label>
                            固定手续费（最小货币单位）{" "}
                            <input
                                type="number"
                                min={0}
                                max={100000000}
                                step={1}
                                required
                                value={fixed}
                                onChange={(e) => setFixed(e.target.value)}
                            />
                        </label>
                        <label>
                            手续费比例（%）{" "}
                            <input
                                type="number"
                                min={0}
                                max={100}
                                step={0.01}
                                required
                                value={percent}
                                onChange={(e) => setPercent(e.target.value)}
                            />
                        </label>
                    </div>
                    <Result
                        {...schema}
                        retry={schema.refresh}
                        empty={payment ? undefined : "暂无可用的支付方式。"}
                    >
                        {schema.data && (
                            <div className="form-grid">
                                {Object.entries(schema.data).map(([id, field]) => (
                                    <Field
                                        key={id}
                                        id={id}
                                        field={{ ...field, sensitive: true }}
                                        value={values[id]}
                                        change={(text) =>
                                            setValues((current) => ({ ...current, [id]: text }))
                                        }
                                    />
                                ))}
                            </div>
                        )}
                    </Result>
                    <div className="actions">
                        <Button type="submit" disabled={!schema.data || !name.trim()}>
                            {operation.pending ? "保存中…" : "保存支付渠道"}
                        </Button>
                        <Button type="button" variant="outline" onClick={close}>
                            取消
                        </Button>
                    </div>
                </fieldset>
            </form>
        </section>
    );
}

export function PaymentsPage({ request, editableConfig }: Props & { editableConfig: boolean }) {
    const channels = useResource<Payment[]>(request, "payment/fetch");
    const methods = useResource<string[]>(request, editableConfig ? "payment/getPaymentMethods" : null);
    const operation = useOperation();
    const [editor, setEditor] = useState<Payment | "create" | null>(null);
    const [search, setSearch] = useState("");
    const [status, setStatus] = useState("");
    const [sort, setSort] = useState("position");
    const [page, setPage] = useState(1);

    const visible = (channels.data ?? [])
        .filter(
            (channel) =>
                `${channel.name} ${channel.payment} ${channel.id}`
                    .toLowerCase()
                    .includes(search.trim().toLowerCase()) &&
                (!status || (status === "enabled") === Boolean(channel.enable)),
        )
        .sort((left, right) =>
            sort === "name"
                ? left.name.localeCompare(right.name, "zh-CN")
                : sort === "newest"
                  ? right.id - left.id
                  : left.sort - right.sort || left.id - right.id,
        );
    const last = Math.max(1, Math.ceil(visible.length / 15));
    const current = Math.min(page, last);

    function mutate(channel: Payment, action: "show" | "drop") {
        const enabled = Boolean(channel.enable);
        const label = action === "drop" ? "删除" : enabled ? "停用" : "启用";
        if (!window.confirm(`确认${label}支付渠道“${channel.name}”？`)) return;
        void operation.run(async () => {
            await post(
                request,
                `payment/${action}`,
                action === "show" ? { id: channel.id, enable: !enabled } : { id: channel.id },
            );
            channels.refresh();
        }, `支付渠道已${label}。`);
    }

    function copyCallback(channel: Payment) {
        if (!channel.notify_url) return;
        const url = channel.notify_url;
        void operation.run(() => navigator.clipboard.writeText(url), "已复制回调地址。");
    }

    return (
        <>
            <section className="panel">
                <div className="panel-head">
                    <div>
                        <h2>支付渠道</h2>
                        <p>管理收款方式、渠道状态和回调配置。</p>
                    </div>
                    {editableConfig && (
                        <Button
                            type="button"
                            disabled={methods.loading || !methods.data?.length || editor !== null}
                            onClick={() => setEditor("create")}
                        >
                            新增渠道
                        </Button>
                    )}
                </div>
                <Feedback error={operation.error} message={operation.message} />
                {methods.error && <Feedback error={methods.error} />}
                {editableConfig && methods.data?.length === 0 && <p>启用支付插件后可添加相应渠道。</p>}
                <div className="toolbar wrap">
                    <label>
                        搜索渠道{" "}
                        <input
                            value={search}
                            onChange={(event) => {
                                setSearch(event.target.value);
                                setPage(1);
                            }}
                        />
                    </label>
                    <label>
                        启用状态
                        <select
                            value={status}
                            onChange={(event) => {
                                setStatus(event.target.value);
                                setPage(1);
                            }}
                        >
                            <option value="">全部</option>
                            <option value="enabled">启用</option>
                            <option value="disabled">停用</option>
                        </select>
                    </label>
                    <label>
                        排序
                        <select
                            value={sort}
                            onChange={(event) => {
                                setSort(event.target.value);
                                setPage(1);
                            }}
                        >
                            <option value="position">渠道顺序</option>
                            <option value="name">名称</option>
                            <option value="newest">最新创建</option>
                        </select>
                    </label>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={operation.pending}
                        onClick={() => {
                            channels.refresh();
                            if (editableConfig) methods.refresh();
                        }}
                    >
                        刷新
                    </Button>
                </div>
                <Result
                    {...channels}
                    retry={channels.refresh}
                    empty={visible.length === 0 ? "暂无匹配的支付渠道。" : undefined}
                >
                    <div className="table-wrap">
                        <table aria-label="已配置支付渠道">
                            <thead>
                                <tr>
                                    <th scope="col">名称 / 支付方式</th>
                                    <th scope="col">状态</th>
                                    <th scope="col">手续费</th>
                                    <th scope="col">回调</th>
                                    <th scope="col">操作</th>
                                </tr>
                            </thead>
                            <tbody>
                                {visible.slice((current - 1) * 15, current * 15).map((channel) => (
                                    <tr key={channel.id}>
                                        <td>
                                            <strong>{channel.name}</strong>
                                            <small>
                                                {channel.payment} · #{channel.id}
                                            </small>
                                        </td>
                                        <td>
                                            {channel.enable ? "已启用" : "已停用"}
                                            {!channel.runtime_available && <small>支付插件不可用</small>}
                                        </td>
                                        <td>
                                            {channel.handling_fee_fixed ?? 0} 最小货币单位 +{" "}
                                            {channel.handling_fee_percent ?? 0}%
                                        </td>
                                        <td>
                                            {editableConfig && channel.notify_url ? (
                                                <button
                                                    type="button"
                                                    className="button button-ghost"
                                                    disabled={operation.pending}
                                                    onClick={() => copyCallback(channel)}
                                                >
                                                    复制地址
                                                </button>
                                            ) : (channel.notify_ready ?? Boolean(channel.notify_url)) ? (
                                                "已配置"
                                            ) : (
                                                "地址未就绪"
                                            )}
                                        </td>
                                        <td>
                                            <div className="inline-actions">
                                                {editableConfig && channel.runtime_available && (
                                                    <button
                                                        type="button"
                                                        disabled={operation.pending || editor !== null}
                                                        onClick={() => setEditor(channel)}
                                                    >
                                                        配置
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    disabled={
                                                        operation.pending ||
                                                        editor !== null ||
                                                        (!channel.enable && !channel.runtime_available)
                                                    }
                                                    onClick={() => mutate(channel, "show")}
                                                >
                                                    {channel.enable ? "停用" : "启用"}
                                                </button>
                                                {editableConfig && !channel.enable && (
                                                    <button
                                                        type="button"
                                                        disabled={operation.pending || editor !== null}
                                                        onClick={() => mutate(channel, "drop")}
                                                    >
                                                        删除
                                                    </button>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <Pagination page={current} last={last} change={setPage} />
                </Result>
                {editor && (
                    <PaymentEditor
                        key={editor === "create" ? "create" : editor.id}
                        request={request}
                        methods={methods.data ?? []}
                        channel={editor === "create" ? null : editor}
                        close={() => setEditor(null)}
                        saved={() => {
                            setEditor(null);
                            channels.refresh();
                            operation.announce("支付渠道已保存。");
                        }}
                    />
                )}
            </section>
            <PaymentTransactions request={request} channels={channels.data ?? []} />
            <PaymentCallbacks request={request} channels={channels.data ?? []} />
        </>
    );
}
