import { useEffect, useState } from "react";
import { Button } from "./components/ui/button";

type Status = {
    checked_at: number | null;
    revision: string | null;
    certificate_expires_at: number | null;
    certificate: "unknown" | "expired" | "expiring" | "valid_at_check";
    sealed_backup: string | null;
    resource_profile: "low" | "standard" | "custom" | null;
    redis_used_bytes: number | null;
    redis_limit_bytes: number | null;
    redis_oom_replies: number | null;
    redis_last_aof_cow_bytes: number | null;
    schedule_running: boolean;
    queue_running: boolean;
};

const profiles = { low: "Low", standard: "Standard", custom: "Custom" };
const memory = (value: number | null) => value === null ? "未知" : (value / (1024 * 1024)).toFixed(1) + " MiB";

const certificates: Record<Status["certificate"], string> = {
    unknown: "未读取到托管证书",
    expired: "记录中的证书已过期，请核对续期",
    expiring: "记录中的证书将在 14 天内过期",
    valid_at_check: "记录中的证书仍在有效期内",
};
const maintenanceCommand = (action: string) =>
    'sudo bash "${VPS_INSTALLER:?请先指定固定新版安装器}" vps ' + action;
const commands = [
    ["检查 HTTPS", "verify-https"],
    ["查看可用版本", "versions"],
    ["创建整机备份", "backup"],
    ["查看备份清单", "backup-list"],
    ["查看服务日志", "logs"],
];

export function VpsMaintenance({ request }: {
    request: (path: string, init: RequestInit) => Promise<Status>;
}) {
    const [status, setStatus] = useState<Status | null>(null);
    const [check, setCheck] = useState(0);
    const [error, setError] = useState("");
    const [feedback, setFeedback] = useState("");
    const [busy, setBusy] = useState(true);

    useEffect(() => {
        const controller = new AbortController();
        void request("system/maintenance-status", { signal: controller.signal }).then((data) => {
            if (!controller.signal.aborted) setStatus(data);
        }).catch((error: Error) => {
            if (!controller.signal.aborted) setError(error.message);
        }).finally(() => {
            if (!controller.signal.aborted) setBusy(false);
        });
        return () => controller.abort();
    }, [request, check]);

    async function copy(action: string) {
        setFeedback("");
        try {
            await navigator.clipboard.writeText(maintenanceCommand(action));
            setFeedback("命令已复制，请在 VPS 的终端执行。");
        } catch {
            setFeedback("无法访问剪贴板，请手动选择并复制命令。");
        }
    }

    return <section className="panel" aria-label="VPS 维护" aria-busy={busy}>
        {error && <p className="alert error" role="alert">{error}</p>}
        {busy && <p role="status">正在读取维护状态…</p>}
        {status && <dl className="facts">
            <dt>最近服务器检查</dt><dd>{status.checked_at ? new Date(status.checked_at * 1000).toLocaleString("zh-CN") : "尚未读取到服务器摘要"}</dd>
            <dt>源码提交</dt><dd>{status.revision ?? "未知"}</dd>
            <dt>证书</dt><dd>{certificates[status.certificate]}{status.certificate_expires_at ? ` · ${new Date(status.certificate_expires_at * 1000).toLocaleDateString("zh-CN")}` : ""}</dd>
            <dt>最近记录的封存备份</dt><dd>{status.sealed_backup ?? "暂无记录"}</dd>
            <dt>面板资源档位</dt><dd>{status.resource_profile ? profiles[status.resource_profile] : "未知"}</dd>
            <dt>Redis 最近观测</dt><dd>{memory(status.redis_used_bytes)} / {status.redis_limit_bytes === 0 ? "未设置上限" : memory(status.redis_limit_bytes)}</dd>
            <dt>Redis 最近 AOF 重写复制开销</dt><dd>{memory(status.redis_last_aof_cow_bytes)}</dd>
            <dt>Redis 内存拒写计数</dt><dd>{status.redis_oom_replies ?? "未知"}</dd>
            <dt>后台任务队列</dt><dd>{status.queue_running ? "检测到队列进程" : "未检测到可用队列"}</dd>
            <dt>定时任务</dt><dd>{status.schedule_running ? "最近两分钟内有运行记录" : "暂未观测到近期运行"}</dd>
        </dl>}
        {(status?.redis_oom_replies ?? 0) > 0 && (
            <p className="alert error" role="alert">Redis 曾达到内存上限。请核对队列、会话及持久化状态。</p>
        )}
        <Button variant="outline" disabled={busy} onClick={() => {
            setStatus(null); setError(""); setBusy(true); setCheck(check + 1);
        }}>重新检查面板状态</Button>
        <h2>在 VPS 终端维护</h2>
        <p>先在终端将 <code>VPS_INSTALLER</code> 设为已审阅的固定新版 install.sh 绝对路径。回滚后仍使用该路径。更新时先选择经过审阅的提交，恢复时先核对备份摘要及数据库和流量账本的版本。</p>
        <div className="toolbar wrap">
            {commands.map(([label, action]) => <Button variant="outline" key={action} onClick={() => void copy(action)}>
                复制「{label}」命令
            </Button>)}
        </div>
        <p className="subtle" role="status">{feedback}</p>
        <details>
            <summary>查看完整命令</summary>
            <ul>{commands.map(([label, action]) => <li key={action}>{label} <code>{maintenanceCommand(action)}</code></li>)}</ul>
        </details>
    </section>;
}
