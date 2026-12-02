import { useState } from "react";
import { Button } from "../components/ui/button";
import { Pagination, Result, timestamp, useResource, type Page, type Props } from "./controls";
import type { Payment } from "./payments";

type Callback = {
    id: number;
    payment_id: number;
    method: string;
    order_id: number | null;
    trade_no: string | null;
    status: string;
    created_at: number;
};

const callbackStatuses = {
    accepted: "已受理",
    duplicate: "重复回调",
    ignored: "已忽略",
    verification_failed: "验签失败",
    order_rejected: "订单拒绝",
    gateway_error: "渠道异常",
};

export function PaymentCallbacks({ request, channels }: Props & { channels: Payment[] }) {
    const [draft, setDraft] = useState({ payment_id: "", status: "", trade_no: "" });
    const [search, setSearch] = useState(draft);
    const [page, setPage] = useState(1);
    const query = new URLSearchParams({ page: String(page), per_page: "20" });
    Object.entries(search).forEach(([key, value]) => {
        if (value) query.set(key, value);
    });
    const callbacks = useResource<Page<Callback>>(request, `payment/callbacks?${query}`);
    const results = callbacks.data;

    return (
        <section className="panel">
            <div className="panel-head">
                <div>
                    <h2>支付回调与异常</h2>
                    <p>记录网关通知的验签及处理结果。订单状态以订单记录为准。</p>
                </div>
                <Button type="button" variant="outline" onClick={callbacks.refresh}>
                    刷新
                </Button>
            </div>
            <form
                className="toolbar wrap"
                onSubmit={(event) => {
                    event.preventDefault();
                    setPage(1);
                    setSearch({ ...draft, trade_no: draft.trade_no.trim() });
                }}
            >
                <label>
                    渠道
                    <select
                        value={draft.payment_id}
                        onChange={(event) => setDraft({ ...draft, payment_id: event.target.value })}
                    >
                        <option value="">全部渠道</option>
                        {channels.map((channel) => (
                            <option key={channel.id} value={channel.id}>
                                {channel.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label>
                    处理结果
                    <select
                        value={draft.status}
                        onChange={(event) => setDraft({ ...draft, status: event.target.value })}
                    >
                        <option value="">全部结果</option>
                        {Object.entries(callbackStatuses).map(([id, label]) => (
                            <option key={id} value={id}>
                                {label}
                            </option>
                        ))}
                    </select>
                </label>
                <label>
                    完整订单号
                    <input
                        maxLength={36}
                        pattern="[A-Za-z0-9_\u002D]+"
                        value={draft.trade_no}
                        onChange={(event) => setDraft({ ...draft, trade_no: event.target.value })}
                    />
                </label>
                <Button type="submit" variant="outline">
                    查询
                </Button>
            </form>
            <Result
                {...callbacks}
                retry={callbacks.refresh}
                empty={results?.items.length === 0 ? "暂无匹配的回调记录。" : undefined}
            >
                {results && (
                    <>
                        <div className="table-wrap">
                            <table aria-label="支付回调，最新在前">
                                <thead>
                                    <tr>
                                        <th scope="col">接收时间</th>
                                        <th scope="col">支付渠道</th>
                                        <th scope="col">订单</th>
                                        <th scope="col">处理结果</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {results.items.map((event) => (
                                        <tr key={event.id}>
                                            <td>{timestamp(event.created_at)}</td>
                                            <td>
                                                {channels.find((channel) => channel.id === event.payment_id)
                                                    ?.name ?? `渠道 #${event.payment_id}`}
                                                <small>{event.method}</small>
                                            </td>
                                            <td>
                                                {event.trade_no || "—"}
                                                {event.order_id && <small>订单 #{event.order_id}</small>}
                                            </td>
                                            <td>
                                                {callbackStatuses[
                                                    event.status as keyof typeof callbackStatuses
                                                ] ?? event.status}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <Pagination
                            page={results.page}
                            last={Math.max(1, Math.ceil(results.total / results.per_page))}
                            change={setPage}
                        />
                    </>
                )}
            </Result>
        </section>
    );
}

type PaidOrder = {
    id: number;
    trade_no: string;
    payment_id: number;
    payment?: { name: string; payment: string } | null;
    total_amount: number;
    paid_at: number;
    payment_source?: string | null;
};

const paymentSources: Record<string, string> = {
    gateway: "网关",
    balance: "账户余额",
    free: "免费订单",
    manual_legacy: "历史人工标记",
    unrecorded: "历史来源未记录",
};

export function PaymentTransactions({ request, channels }: Props & { channels: Payment[] }) {
    const [draft, setDraft] = useState({ channel: "", search: "" });
    const [filters, setFilters] = useState(draft);
    const [page, setPage] = useState(1);
    const [sort, setSort] = useState("paid_at");
    const orders = useResource<{ items: PaidOrder[]; last_page: number; current_page: number }>(
        request,
        "order/fetch",
        JSON.stringify({
            current: page,
            pageSize: 20,
            include_meta: true,
            payment_status: "paid",
            q: filters.search || undefined,
            payment_id: filters.channel ? Number(filters.channel) : undefined,
            filter: [{ id: "payment_id", value: "notnull:" }],
            sort: [{ id: sort, desc: true }],
        }),
    );

    return (
        <section className="panel">
            <div className="panel-head">
                <div>
                    <h2>支付交易</h2>
                    <p>以面板已记录支付时间且关联收款渠道的订单为准。</p>
                </div>
                <Button type="button" variant="outline" onClick={orders.refresh}>
                    刷新
                </Button>
            </div>
            <form
                className="toolbar wrap"
                onSubmit={(event) => {
                    event.preventDefault();
                    setPage(1);
                    setFilters({ ...draft, search: draft.search.trim() });
                }}
            >
                <label>
                    收款渠道
                    <select
                        value={draft.channel}
                        onChange={(event) => setDraft({ ...draft, channel: event.target.value })}
                    >
                        <option value="">全部渠道</option>
                        {channels.map((channel) => (
                            <option key={channel.id} value={channel.id}>
                                {channel.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label>
                    订单号或账户
                    <input
                        value={draft.search}
                        maxLength={100}
                        onChange={(event) => setDraft({ ...draft, search: event.target.value })}
                    />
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
                        <option value="paid_at">最近支付</option>
                        <option value="total_amount">金额从高到低</option>
                    </select>
                </label>
                <Button type="submit" variant="outline">
                    查询
                </Button>
            </form>
            <Result
                {...orders}
                retry={orders.refresh}
                empty={orders.data?.items.length === 0 ? "暂无匹配的支付交易。" : undefined}
            >
                {orders.data && (
                    <>
                        <div className="table-wrap">
                            <table aria-label="支付交易">
                                <thead>
                                    <tr>
                                        <th scope="col">订单号</th>
                                        <th scope="col">支付渠道</th>
                                        <th scope="col">订单金额（最小货币单位）</th>
                                        <th scope="col">支付时间</th>
                                        <th scope="col">记录来源</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {orders.data.items.map((order) => (
                                        <tr key={order.id}>
                                            <td>{order.trade_no}</td>
                                            <td>{order.payment?.name ?? `渠道 #${order.payment_id}`}</td>
                                            <td>{order.total_amount}</td>
                                            <td>{timestamp(order.paid_at)}</td>
                                            <td>{paymentSources[order.payment_source ?? ""] ?? "未知"}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <Pagination
                            page={orders.data.current_page}
                            last={orders.data.last_page}
                            change={setPage}
                        />
                    </>
                )}
            </Result>
        </section>
    );
}
