import { ResponsiveTable } from "./ResponsiveTable";
import { useState, type FormEvent } from "react";
import { Button } from "./components/ui/button";
import { useScopedRead } from "./useScopedRead";
import { date } from "./display";

type Invite = {
    id: number; plan_id: number | null; plan_name: string | null; user_id: number | null;
    expires_at: number; status: "available" | "used" | "revoked" | "expired";
};
type InvitePage = { items: Invite[]; page: number; has_more: boolean };
const labels = { available: "未使用", used: "已使用", revoked: "已撤销", expired: "已过期" };

export function AccountInvitations({ request, plans }: {
    request: (path: string, init?: RequestInit) => Promise<any>;
    plans: { id: number; name: string }[];
}) {
    const [open, setOpen] = useState(false);
    const [page, setPage] = useState(1);
    const [plan, setPlan] = useState("");
    const [issued, setIssued] = useState<{ code: string; expires_at: number } | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const [feedback, setFeedback] = useState("");
    const invites = useScopedRead<InvitePage>(open ? "invitations?page=" + page : null, request);

    async function change(operation: () => Promise<void>) {
        if (busy) return;
        setBusy(true);
        setError("");
        setFeedback("");
        try {
            await operation();
            invites.retry();
        } catch (err) {
            setError(err instanceof Error ? err.message : "操作失败，请重试。");
            invites.retry();
        } finally {
            setBusy(false);
        }
    }

    function issue(event: FormEvent) {
        event.preventDefault();
        void change(async () => {
            const result = await request("invitations", {
                method: "POST", body: JSON.stringify({ plan_id: plan === "" ? null : Number(plan) }),
            });
            setIssued(result);
            setPage(1);
        });
    }

    return <details className="panel" onToggle={(event) => {
        const visible = event.currentTarget.open;
        setOpen(visible);
        if (!visible) { setIssued(null); setFeedback(""); }
    }}>
        <summary>注册邀请码</summary>
        <p>邀请码仅可用一次，24 小时过期。只在生成时显示，注册后不需要邀请码登录。</p>
        <form className="toolbar wrap" onSubmit={issue}>
            <label>注册后访问策略 <select value={plan} onChange={(event) => setPlan(event.target.value)}>
                <option value="">仅注册，不开通代理</option>
                {plans.map(({ id, name }) => <option value={id} key={id}>{name}</option>)}
            </select></label>
            <Button type="submit" disabled={busy || issued !== null}>生成邀请码</Button>
        </form>
        {issued && <div className="toolbar wrap">
            <label>本次生成的邀请码 <input readOnly value={issued.code} onFocus={(event) => event.target.select()} /></label>
            <Button type="button" variant="outline" onClick={() => {
                if (!navigator.clipboard) {
                    setFeedback("无法自动复制，请选中后手动复制。");
                    return;
                }
                void navigator.clipboard.writeText(issued.code).then(
                    () => setFeedback("已复制邀请码。"),
                    () => setFeedback("无法自动复制，请选中后手动复制。"),
                );
            }}>复制</Button>
            <Button type="button" variant="outline" onClick={() => { setIssued(null); setFeedback(""); }}>隐藏邀请码</Button>
            <small>到期：{date(issued.expires_at)}</small>
        </div>}
        {feedback && <p role="status">{feedback}</p>}
        {error && <p className="alert error" role="alert">{error}</p>}
        {invites.pending && <p role="status">正在读取邀请码…</p>}
        {invites.error && <p role="alert">{invites.error} <Button variant="outline" onClick={invites.retry}>重试</Button></p>}
        {invites.data && <>
            {invites.data.items.length === 0 ? <p className="empty">本页没有邀请码。</p> :
                <div><ResponsiveTable label="邀请码列表"><table>
                    <thead><tr><th>编号</th><th>访问策略</th><th>到期</th><th>状态</th><th>操作</th></tr></thead>
                    <tbody>{invites.data.items.map((invite) => <tr key={invite.id}>
                        <td>{invite.id}</td><td>{invite.plan_name ?? (invite.plan_id ? "策略不可用" : "不分配")}</td>
                        <td>{date(invite.expires_at)}</td><td>{labels[invite.status]}{invite.user_id ? ` · 用户 ${invite.user_id}` : ""}</td>
                        <td>{invite.status === "available" && <Button variant="outline" disabled={busy}
                            onClick={() => {
                                if (!window.confirm(`撤销邀请码 #${invite.id}？`)) return;
                                void change(async () => {
                                    await request(`invitations/${invite.id}`, { method: "DELETE" });
                                    setFeedback("邀请码已撤销。");
                                });
                            }}>撤销</Button>}</td>
                    </tr>)}</tbody>
                </table></ResponsiveTable></div>}
            <div className="toolbar wrap">
                <Button variant="outline" disabled={page === 1 || busy} onClick={() => setPage((n) => n - 1)}>上一页</Button>
                <span>第 {page} 页</span>
                <Button variant="outline" disabled={!invites.data.has_more || busy} onClick={() => setPage((n) => n + 1)}>下一页</Button>
            </div>
        </>}
    </details>;
}
