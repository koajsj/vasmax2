import { ResponsiveTable } from "./ResponsiveTable";
import React, { useEffect, useState } from "react";
import { Button } from "./components/ui/button";

export type AdminRequest = (path: string, init?: RequestInit) => Promise<any>;

const roles: Record<string, string> = {
    full: "完整权限",
    billing: "访问策略",
    operations: "节点运营",
    observer: "只读观察",
};

type Administrator = {
    id: number;
    username: string | null;
    email: string | null;
    administrator_role: string | null;
    last_login_at: number | null;
};

export function AdminRoles({ request }: { request: AdminRequest }) {
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState("");
    const [query, setQuery] = useState("");
    const [id, setId] = useState("");
    const [role, setRole] = useState("operations");
    const [rows, setRows] = useState<Administrator[]>([]);
    const [more, setMore] = useState(false);
    const [revision, setRevision] = useState(0);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState("");
    const [message, setMessage] = useState("");

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        setError("");
        const filters = new URLSearchParams({ page: String(page), q: query });
        void request(`vasmax/administrators?${filters}`, { signal: controller.signal })
            .then((result) => {
                if (controller.signal.aborted) return;
                setRows(result.items);
                setMore(result.has_more);
            })
            .catch((err: Error) => {
                if (controller.signal.aborted) return;
                setRows([]);
                setMore(false);
                setError(err.message);
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });
        return () => controller.abort();
    }, [request, page, query, revision]);

    async function changeRole(event: React.FormEvent) {
        event.preventDefault();
        if (saving || !/^[1-9]\d{0,9}$/.test(id)) return;
        const action = role ? `分配${roles[role]}权限` : "撤销管理员权限";
        if (!window.confirm(`确认对账号 #${id} ${action}？该账号需要重新登录。`)) return;
        setSaving(true);
        setError("");
        setMessage("");
        try {
            await request(`vasmax/administrators/${id}`, {
                method: "PUT",
                body: JSON.stringify({ role: role || null }),
            });
            setMessage(`账号 #${id} 权限已更新，现有会话已撤销。`);
            setRevision((value) => value + 1);
        } catch (err) {
            setError((err as Error).message);
        } finally {
            setSaving(false);
        }
    }

    return (
        <section className="panel">
            <h2>管理员与权限</h2>
            <p>按用户 ID 分配范围。访问策略管理员可管理方案，节点运营可查看审计并发起断连，只读观察可查看总览和流量。</p>
            {error && <p role="alert" className="alert error">{error}</p>}
            {message && <p role="status" className="alert success">{message}</p>}
            <form className="toolbar wrap" onSubmit={changeRole}>
                <label>用户 ID <input required value={id} inputMode="numeric" pattern="[1-9][0-9]{0,9}" onChange={(e) => setId(e.target.value)} /></label>
                <label>权限 <select value={role} onChange={(e) => setRole(e.target.value)}>
                    <option value="operations">节点运营</option><option value="billing">访问策略</option>
                    <option value="observer">只读观察</option><option value="">撤销权限</option>
                </select></label>
                <Button type="submit" disabled={saving || !id}>保存权限</Button>
            </form>
            <form className="toolbar wrap" onSubmit={(e) => { e.preventDefault(); setQuery(search.trim()); setPage(1); }}>
                <label>管理员搜索 <input maxLength={64} value={search} onChange={(e) => setSearch(e.target.value)} /></label>
                <Button type="submit" variant="outline">搜索</Button>
            </form>
            {loading ? <p role="status">加载管理员…</p> : !rows.length ? <p className="empty">暂无匹配管理员</p> :
                <ResponsiveTable label="管理员列表"><table>
                    <thead><tr><th>ID</th><th>账号</th><th>权限</th><th>最近登录</th><th>操作</th></tr></thead>
                    <tbody>{rows.map((row) => <tr key={row.id}>
                        <td>{row.id}</td><td>{row.username || row.email || "—"}</td>
                        <td>{roles[row.administrator_role ?? "full"] || "未知"}</td>
                        <td>{row.last_login_at ? new Date(row.last_login_at * 1000).toLocaleString() : "—"}</td>
                        <td>{row.administrator_role && <button onClick={() => {
                            setId(String(row.id)); setRole(row.administrator_role!);
                        }}>选择</button>}</td>
                    </tr>)}</tbody>
                </table></ResponsiveTable>}
            <div className="toolbar">
                <Button variant="outline" disabled={loading || page === 1} onClick={() => setPage(page - 1)}>上一页</Button>
                <span>第 {page} 页</span>
                <Button variant="outline" disabled={loading || !more} onClick={() => setPage(page + 1)}>下一页</Button>
            </div>
        </section>
    );
}
