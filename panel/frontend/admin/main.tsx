import { loadCaptcha, requestRecaptchaToken, type CaptchaApi } from "../shared/captcha-provider";
import { captchaWidgetSize } from "../shared/captcha-size";
import { ResponsiveTable } from "./ResponsiveTable";
import React, { useCallback, useEffect, useRef, useState } from "react";
import { createRoot } from "react-dom/client";
import { Button } from "./components/ui/button";
import { AccountDialog, type AccountAction } from "./AccountDialog";
import { AdminRoles } from "./AdminRoles";
import { NodeDetails } from "./NodeDetails";
import { PlansPage } from "./PlansPage";
import { PluginsPage, SystemConfigPage } from "./SettingsPages";
import { NoticesPage } from "./NoticesPage";
import { InitialSetup } from "./InitialSetup";
import { VpsMaintenance } from "./VpsMaintenance";
import { DashboardPages } from "./DashboardPages";
import { UserDetail } from "./UserDetail";
import { number, bytes, combinedBytes, date, stateLabel } from "./display";
import { useScopedRead } from "./useScopedRead";
import { ModalFrame } from "./settings/controls";
import "./admin.css";

declare global {
    interface Window {
        VASMAX_ADMIN_PATH: string;
    }
}
type RecordValue = Record<string, any>;

type Section =
    | "setup"
    | "maintenance"
    | "administrators"
    | "plans"
    | "plugins"
    | "config"
    | "notices"
    | "overview"
    | "users"
    | "traffic"
    | "online"
    | "nodes"
    | "devices"
    | "security"
    | "audit"
    | "operations"
    | "settings";
const prefix = `/api/v2/${encodeURIComponent(window.VASMAX_ADMIN_PATH)}`;
const sessionKey = "vasmax.admin.authorization";
const sessionExpiredKey = "vasmax.admin.session-expired";
const logoutResultKey = "vasmax.admin.logout-result";
// The existing published admin stores its bearer in a JSON envelope under this key.
try {
    const saved = JSON.parse(
        localStorage.getItem("XBOARD_ACCESS_TOKEN") || "null",
    );
    if (
        !sessionStorage.getItem(sessionKey) &&
        typeof saved?.value === "string" &&
        (saved.expire == null || saved.expire > Date.now())
    ) {
        sessionStorage.setItem(sessionKey, saved.value);
    }
} catch {
    /* Continue with the standalone login. */
}
const labels: Record<Section, string> = {
    overview: "系统总览",
    setup: "首次设置",
    maintenance: "服务器维护",
    users: "用户管理",
    devices: "设备管理",
    plans: "访问策略",
    nodes: "节点管理",
    online: "在线监控",
    audit: "网站访问审计",
    traffic: "流量分析",
    notices: "公告",
    plugins: "插件管理",
    administrators: "管理员管理",
    security: "安全设置",
    config: "系统配置",
    operations: "操作日志",
    settings: "保留期设置",
};
const navigationGroups: { label: string; sections: Section[]; advanced?: Section[] }[] = [
    { label: "概览", sections: ["overview", "setup"] },
    { label: "用户", sections: ["users", "plans", "devices"] },
    { label: "节点", sections: ["nodes", "online"] },
    { label: "用量", sections: ["traffic", "audit"] },
    {
        label: "系统", sections: ["maintenance", "security", "administrators", "config"],
        advanced: ["operations", "settings", "notices", "plugins"],
    },
];

const sectionDescriptions: Record<Section, string> = {
    overview: "汇总账户、节点和流量。未知数据不会视为零。",
    setup: "按顺序核对面板、节点和第一个访问账号。",
    maintenance: "查看最近一次服务器检查、备份和资源观测。",
    users: "管理账户状态、访问范围和流量额度。",
    devices: "追踪已登记设备、凭证和节点同步状态。",
    plans: "管理账号所继承的节点、协议和用量规则。",
    nodes: "查看节点状态、策略和应用回执。",
    online: "查看已观测到的连接及节点覆盖。",
    audit: "按节点与时间查找访问记录。",
    traffic: "分开看托管核心与旧节点计量。",
    notices: "管理用户中心可见的通知。",
    plugins: "管理面板插件和运行状态。",
    administrators: "管理后台账号与页面权限。",
    security: "管理验证及管理员登录保护。",
    config: "查看并配置面板行为。",
    operations: "查阅后台操作记录。",
    settings: "配置审计记录与汇总的保留期。",
};

async function responsePayload(response: Response) {
    try {
        return await response.json();
    } catch (error) {
        if (error instanceof SyntaxError) return null;
        throw error;
    }
}

async function fetchResponse(
    path: string,
    init: RequestInit = {},
    auth = true,
): Promise<Response> {
    const token = sessionStorage.getItem(sessionKey);
    const response = await fetch(path, {
        ...init,
        headers: {
            Accept: "application/json",
            ...(init.body ? { "Content-Type": "application/json" } : {}),
            ...(auth && token ? { Authorization: token } : {}),
            ...init.headers,
        },
        cache: "no-store",
        credentials: "omit",
        referrerPolicy: "no-referrer",
    });
    if (!response.ok) {
        const payload = await responsePayload(response);
        if (auth && token && sessionStorage.getItem(sessionKey) === token && path.startsWith(`${prefix}/`) &&
            (response.status === 401 || (response.status === 403 && payload?.message === "Unauthorized"))) {
            sessionStorage.removeItem(sessionKey);
            localStorage.removeItem("XBOARD_ACCESS_TOKEN");
            sessionStorage.setItem(sessionExpiredKey, "1");
            window.location.reload();
        }
        const details = Object.values(payload?.errors || {}).flat().join("，");
        throw new Error(details || payload?.message || `请求失败 (${response.status})`);
    }
    return response;
}

async function request(path: string, init?: RequestInit, auth = true): Promise<any> {
    const response = await fetchResponse(path, init, auth);
    const payload = await responsePayload(response);
    if (!payload || !Object.hasOwn(payload, "data")) throw new Error("服务端响应格式无效");
    return payload.data;
}
const adminRequest = (path: string, init?: RequestInit) => request(`${prefix}/${path}`, init);

async function downloadCsv(path: string, fallbackName: string) {
    const token = sessionStorage.getItem(sessionKey);
    const response = await fetchResponse(path);
    if (!response.headers.get("Content-Type")?.toLowerCase().startsWith("text/csv")) {
        throw new Error("服务端没有返回 CSV 文件。");
    }
    const filename = /filename="?([a-zA-Z0-9_.-]+)"?/i.exec(response.headers.get("Content-Disposition") ?? "")?.[1];
    const csv = await response.blob();
    if (sessionStorage.getItem(sessionKey) !== token) return;
    const objectUrl = URL.createObjectURL(csv);
    const link = document.createElement("a");
    link.href = objectUrl;
    link.download = filename || fallbackName;
    document.body.append(link);
    try {
        link.click();
    } finally {
        link.remove();
        // Some mobile browsers resolve the blob after the click handler has returned.
        window.setTimeout(() => URL.revokeObjectURL(objectUrl), 60_000);
    }
}


type AdminSession = { role: string; sections: Section[] | null; initial_setup_pending: boolean };

type AuditResult = {
    data: RecordValue[];
    pagination: { page: number; has_more: boolean };
    window: { from: number; to: number };
};


const send = (
    url: string,
    body: object,
    method = "POST",
    headers: HeadersInit = {},
) => request(url, { method, body: JSON.stringify(body), headers });

type SecurityCard = {
    card: Record<string, Record<number, string>>;
    cols: string[];
    rows: number[];
};

function AdminSecurityCard() {
    const endpoint = `${prefix}/security-card`;
    const { data: status, error: statusError, pending, retry } = useScopedRead<{
        enabled: boolean;
        required: boolean;
    }>(`${endpoint}/status`, request);
    const [card, setCard] = useState<SecurityCard | null>(null);
    const [currentPassword, setCurrentPassword] = useState("");
    const [message, setMessage] = useState("");
    const [error, setError] = useState("");
    const [busy, setBusy] = useState(false);

    async function change(action: "generate" | "view" | "disable") {
        if (
            action === "generate" &&
            status?.enabled &&
            !window.confirm("生成新密保卡后，当前密保卡将立即失效。继续？")
        )
            return;
        if (
            action === "disable" &&
            (status?.required || !window.confirm("停用当前密保卡？"))
        )
            return;

        if (!currentPassword) {
            setError("请输入当前密码。");
            return;
        }

        setBusy(true);
        setError("");
        setMessage("");
        setCard(null);
        try {
            const response = await request(`${endpoint}/${action}`, {
                method: "POST", body: JSON.stringify({ current_password: currentPassword }), signal: AbortSignal.timeout(30000),
            });
            if (action === "disable") {
                if (response !== true) throw new Error("未收到停用确认。");
            } else {
                if (!response?.card || !Array.isArray(response.cols) || !Array.isArray(response.rows)) {
                    throw new Error("未收到完整的密保卡，请重新查看。");
                }
                setCard(response);
            }
            if (action !== "view") {
                setMessage(
                    action === "generate"
                        ? "密保卡已生成，请妥善保存。"
                        : "密保卡已停用。",
                );
            }
        } catch (e) {
            setError(e instanceof DOMException && e.name === "TimeoutError"
                ? "请求超时。请先核对密保卡状态，若已启用可查看当前卡片。" : (e as Error).message);
        } finally {
            // A lost mutation response does not tell us whether the card changed.
            if (action !== "view") retry();
            setCurrentPassword("");
            setBusy(false);
        }
    }

    return (
        <section className="panel">
            <div className="panel-head">
                <div>
                    <h2>管理员密保卡</h2>
                    <p>
                        {status
                            ? status.enabled
                                ? "已启用"
                                : "未启用"
                            : pending ? "正在读取状态…" : "状态暂不可用"}
                        {status?.required && " · 全局验证开启时可重新生成密保卡。"}
                    </p>
                </div>
                <div className="toolbar">
                    <Button
                        variant="outline"
                        disabled={busy || !status}
                        onClick={() => void change("generate")}
                    >
                        {status?.enabled ? "重新生成" : "生成密保卡"}
                    </Button>
                    <Button
                        variant="outline"
                        disabled={busy || (!card && !status?.enabled)}
                        onClick={() =>
                            card ? setCard(null) : void change("view")
                        }
                    >
                        {card ? "隐藏卡片" : "查看卡片"}
                    </Button>
                    <Button
                        variant="outline"
                        disabled={busy || !status?.enabled || status.required}
                        onClick={() => void change("disable")}
                    >
                        停用
                    </Button>
                </div>
            </div>
            {statusError && <div className="alert error" role="alert">
                密保卡状态读取失败。{statusError}{" "}
                <Button variant="outline" onClick={retry}>重新读取</Button>
            </div>}
            <label>
                当前密码
                <input
                    type="password"
                    autoComplete="current-password"
                    maxLength={1024}
                    value={currentPassword}
                    onChange={(event) => setCurrentPassword(event.target.value)}
                    disabled={busy}
                />
            </label>
            {message && (
                <p className="alert success" role="status">
                    {message}
                </p>
            )}
            {error && (
                <p className="alert error" role="alert">
                    {error}
                </p>
            )}
            {card && (
                <div><ResponsiveTable label="密保卡">
                    <table aria-label="密保卡">
                        <thead>
                            <tr>
                                <th scope="col">行</th>
                                {card.cols.map((col) => (
                                    <th scope="col" key={col}>
                                        {col}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {card.rows.map((row) => (
                                <tr key={row}>
                                    <th scope="row">{row}</th>
                                    {card.cols.map((col) => (
                                        <td key={col}>
                                            {card.card[col]?.[row]}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table></ResponsiveTable>
                </div>
            )}
        </section>
    );
}

function NodeShareLink() {
    const [link, setLink] = useState("");
    const [result, setResult] = useState<RecordValue | null>(null);
    const [error, setError] = useState("");
    const [busy, setBusy] = useState(false);

    async function parse(event: React.FormEvent) {
        event.preventDefault();
        setError("");
        setResult(null);
        setBusy(true);
        try {
            setResult(
                await send(`${prefix}/server/manage/parse-share-link`, {
                    link,
                }),
            );
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setLink("");
            setBusy(false);
        }
    }

    return (
        <section className="panel">
            <div className="panel-head">
                <h2>解析节点分享链接</h2>
            </div>
            <form className="toolbar" onSubmit={(event) => void parse(event)}>
                <label>
                    分享链接
                    <input
                        type="password"
                        autoComplete="off"
                        maxLength={8192}
                        required
                        value={link}
                        onChange={(event) => setLink(event.target.value)}
                    />
                </label>
                <Button type="submit" disabled={busy || !link.trim()}>
                    解析
                </Button>
            </form>
            {error && (
                <p className="alert error" role="alert">
                    {error}
                </p>
            )}
            {result && (
                <div className="table-wrap">
                    <pre aria-label="节点参数">
                        {JSON.stringify(result, null, 2)}
                    </pre>
                </div>
            )}
        </section>
    );
}

function Login({ onLogin }: { onLogin: () => void }) {
    const [bundle, setBundle] = useState<RecordValue | null>(null);
    const [username, setUsername] = useState("");
    const [password, setPassword] = useState("");
    const [answers, setAnswers] = useState<RecordValue>({});
    const [error, setError] = useState(() => sessionStorage.getItem(sessionExpiredKey) ? "管理会话已失效，请重新登录。" : "");
    const [busy, setBusy] = useState(false);
    const [passwordSetup, setPasswordSetup] = useState(false);
    const [logoutResult, setLogoutResult] = useState(() => sessionStorage.getItem(logoutResultKey));
    const captchaHost = useRef<HTMLDivElement>(null);
    const providerRef = useRef<CaptchaApi | null>(null);
    const bundleRequest = useRef<AbortController | null>(null);
    const [externalToken, setExternalToken] = useState("");
    const [captchaReady, setCaptchaReady] = useState(false);
    const [captchaError, setCaptchaError] = useState("");
    const [captchaLoading, setCaptchaLoading] = useState(true);
    const refresh = useCallback(async () => {
        bundleRequest.current?.abort();
        const controller = new AbortController();
        bundleRequest.current = controller;
        setCaptchaLoading(true);
        setCaptchaError("");
        setBundle(null);
        setAnswers({});
        setExternalToken("");
        setCaptchaReady(false);
        try {
            const signal = AbortSignal.any([controller.signal, AbortSignal.timeout(15000)]);
            const data = await request("/api/v2/captcha/bundle?scene=admin", { signal }, false);
            if (!controller.signal.aborted) setBundle(data);
        } catch (e) {
            if (!controller.signal.aborted) setCaptchaError(
                e instanceof DOMException && e.name === "TimeoutError" ? "验证码请求超时，请重试。" : (e as Error).message,
            );
        } finally {
            if (!controller.signal.aborted) setCaptchaLoading(false);
        }
    }, []);
    useEffect(() => {
        sessionStorage.removeItem(sessionExpiredKey);
        sessionStorage.removeItem(logoutResultKey);
        void refresh();
        return () => bundleRequest.current?.abort();
    }, [refresh]);
    const external = bundle?.types?.find(
        (item: RecordValue) => item.type === "third_party",
    );
    const provider = external?.provider;
    const siteKey = external?.site_key;
    useEffect(() => {
        if (!provider) return;
        let active = true;
        void (async () => {
            try {
                const client = await loadCaptcha(provider, siteKey);
                if (!active) return;
                providerRef.current = client;
                if (provider !== "recaptcha-v3") {
                    if (!captchaHost.current)
                        throw new Error("验证码区域不可用");
                    captchaHost.current.replaceChildren();
                    client.render(captchaHost.current, {
                        sitekey: siteKey,
                        size: captchaWidgetSize(captchaHost.current),
                        callback: (value: string) => {
                            if (!active) return;
                            setCaptchaError("");
                            setExternalToken(value);
                        },
                        "expired-callback": () => { if (active) setExternalToken(""); },
                        "error-callback": () => {
                            if (active) {
                                setExternalToken("");
                                setCaptchaError("验证码暂不可用，请重试。");
                            }
                        },
                    });
                }
                setCaptchaReady(true);
            } catch (e) {
                if (active) setCaptchaError((e as Error).message);
            }
        })();
        return () => {
            active = false;
            providerRef.current = null;
        };
    }, [external, provider, siteKey]);
    async function submit(e: React.FormEvent) {
        e.preventDefault();
        if (busy || !bundle || captchaError || (external && (!captchaReady || (provider !== "recaptcha-v3" && !externalToken)))) return;
        setBusy(true);
        setError("");
        setPasswordSetup(false);
        setLogoutResult(null);
        try {
            const form: RecordValue = {
                ...(username.includes("@")
                    ? { email: username }
                    : { username }),
                password,
            };
            for (const kind of ["char", "math"])
                if (bundle?.[kind]) {
                    form[`${kind}_captcha_id`] = bundle[kind].captcha_id;
                    form[`${kind}_captcha_input`] = answers[kind] || "";
                }
            if (bundle?.security_card) {
                form.security_card_challenge_id =
                    bundle.security_card.challenge_id;
                form.security_card_answers = bundle.security_card.positions.map(
                    (p: string) => answers[p] || "",
                );
            }
            if (provider) {
                let token = externalToken;
                if (provider === "recaptcha-v3") {
                    token = await requestRecaptchaToken(providerRef.current!, siteKey);
                }
                form[
                    provider === "turnstile"
                        ? "turnstile_token"
                        : provider === "recaptcha-v3"
                          ? "recaptcha_v3_token"
                          : "recaptcha_data"
                ] = token;
            }
            const data = await request("/api/v1/passport/auth/login", {
                method: "POST", body: JSON.stringify(form), signal: AbortSignal.timeout(30000),
            }, false);
            if (!data?.auth_data) throw new Error("登录响应缺少认证信息");
            if (!data.is_admin || data.must_change_password) {
                const revoked = await request("/api/v1/passport/auth/logout", {
                    method: "POST", headers: { Authorization: data.auth_data }, signal: AbortSignal.timeout(8000),
                }, false).catch(() => false);
                setPasswordSetup(Boolean(data.is_admin && data.must_change_password));
                const reason = data.is_admin ? "请先到个人中心修改初始密码。" : "此账号没有管理权限。";
                throw new Error(revoked === true ? reason : reason + "本机未保存凭据，服务端会话撤销未确认。");
            }
            sessionStorage.setItem(sessionKey, data.auth_data);
            setPassword("");
            onLogin();
        } catch (error) {
            setPassword("");
            setError(error instanceof DOMException && error.name === "TimeoutError"
                ? "登录请求超时，请重新验证后再试。" : (error as Error).message);
            await refresh();
        } finally {
            setBusy(false);
        }
    }
    return (
        <div className="login-layout">
            <section className="login-intro signal-surface" aria-label="VasmaX 管理中心">
                <div className="brandmark" aria-hidden="true">V</div>
                <div><p className="signal-kicker">VASMAX / ADMIN</p>
                    <p className="login-display">掌握接入，<br />看清状态。</p>
                    <p className="login-intro-note">节点、账号与流量的私有管理面板。</p>
                </div>
            </section>
            <form className="login-panel" aria-labelledby="admin-login-title" onSubmit={submit}>
                <p className="workspace-code">管理员入口</p>
                <h1 id="admin-login-title">登录管理中心</h1>
                <p>使用管理员账号登录。</p>
                {logoutResult && (
                    <p role="status" className={logoutResult === "confirmed" ? "alert success" : "alert error"}>
                        {logoutResult === "confirmed"
                            ? "本机登录已清除，服务端已确认注销。"
                            : "本机登录已清除，服务端注销未获确认。"}
                    </p>
                )}
                <label>
                    用户名或邮箱
                    <input
                        autoComplete="username"
                        required
                        value={username}
                        onChange={(e) => setUsername(e.target.value)}
                    />
                </label>
                <label>
                    密码
                    <input
                        autoComplete="current-password"
                        type="password"
                        required
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                    />
                </label>
                {["char", "math"].map(
                    (kind) =>
                        bundle?.[kind] && (
                            <label key={kind}>
                                {kind === "char" ? "字符验证码" : "算术验证码"}
                                <span className="captcha">
                                    <img
                                        src={bundle[kind].image}
                                        alt="验证码"
                                    />
                                    <input
                                        required
                                        value={answers[kind] || ""}
                                        onChange={(e) =>
                                            setAnswers({
                                                ...answers,
                                                [kind]: e.target.value,
                                            })
                                        }
                                    />
                                </span>
                            </label>
                        ),
                )}
                {bundle?.security_card && (
                    <fieldset>
                        <legend>密保卡</legend>
                        {bundle.security_card.positions.map((p: string) => (
                            <label key={p}>
                                {p}
                                <input
                                    required
                                    value={answers[p] || ""}
                                    onChange={(e) =>
                                        setAnswers({
                                            ...answers,
                                            [p]: e.target.value,
                                        })
                                    }
                                />
                            </label>
                        ))}
                    </fieldset>
                )}
                {external && provider !== "recaptcha-v3" && (
                    <div ref={captchaHost} aria-label="安全验证" />
                )}
                {error && (
                    <p className="error" role="alert">
                        {error}
                    </p>
                )}
                {passwordSetup && <a href="/account?login=admin">前往管理员改密</a>}
                {captchaError && <p className="error" role="alert">{captchaError}</p>}
                {captchaError && <Button type="button" variant="outline" disabled={busy || captchaLoading}
                    onClick={() => void refresh()}>重试加载验证码</Button>}
                {!captchaError && (captchaLoading || (external && !captchaReady)) &&
                    <p role="status">正在准备验证码…</p>}
                <Button
                    disabled={
                        busy ||
                        !bundle ||
                        Boolean(captchaError) ||
                        (external &&
                            (!captchaReady ||
                                (provider !== "recaptcha-v3" &&
                                    !externalToken)))
                    }
                    type="submit"
                >
                    {busy ? "登录中…" : "登录"}
                </Button>
            </form>
        </div>
    );
}

type ConnectionNode = {
    id: number;
    name: string;
    protocol: string;
    count: number | null;
    reported_at: number | null;
    status: "ready" | "unavailable" | "unsupported";
    source: "flowcore" | "stock" | null;
};
type LiveConnection = {
    connection_id: string;
    user_id: number;
    device_id?: string;
    network: "tcp" | "udp";
    node_id?: number;
    node_name?: string;
    core_type?: string;
    destination?: string | null;
    destination_ip?: string | null;
    start_time?: number | null;
    last_seen?: number | null;
    reported_at?: number | null;
    connection_status?: string | null;
    upload_bytes?: number | null;
    download_bytes?: number | null;
};
type ConnectionSnapshot = {
    items: LiveConnection[];
    count: number;
    reported_at: number;
    source?: string | null;
    covered_nodes?: number;
    total_nodes?: number;
    truncated?: boolean;
    snapshot_truncated?: boolean;
};
type DisconnectResult = {
    server_id: number;
    status: string;
    matched?: number;
    confirmed?: number;
    remaining?: number | null;
};
type DisconnectBatch = {
    id: string | null;
    queued: number;
    unsupported: number;
    unavailable: DisconnectResult[];
};
const connectionStatus: Record<string, string> = {
    ready: "可操作",
    unavailable: "暂不可用",
    unsupported: "协议未接入",
    busy: "有命令处理中",
    queued: "待节点领取",
    dispatched: "已下发，等待回执",
    observed_absent: "复查已无目标连接",
    no_match: "执行时未找到目标连接",
    partial: "部分确认",
    failed: "核心操作或复查失败",
    unknown: "已下发，结果未知",
    not_sent: "命令未下发",
};

async function readConnections(path: string, signal: AbortSignal) {
    try {
        return await request(path, { signal: AbortSignal.any([signal, AbortSignal.timeout(15000)]) });
    } catch (error) {
        if (error instanceof DOMException && error.name === "TimeoutError")
            throw new Error("读取节点数据超时，请稍后重试。");
        throw error;
    }
}

function OnlineConnections({
    initialAccount,
    batch,
    setBatch,
}: {
    initialAccount: string;
    batch: DisconnectBatch | null;
    setBatch: (batch: DisconnectBatch) => void;
}) {
    const endpoint = `${prefix}/vasmax/connections`;
    const [nodes, setNodes] = useState<ConnectionNode[]>([]);
    const [server, setServer] = useState("");
    const [snapshot, setSnapshot] = useState<ConnectionSnapshot | null>(null);
    const [scope, setScope] = useState<"account" | "device">("account");
    const [target, setTarget] = useState(initialAccount);
    const [results, setResults] = useState<DisconnectResult[]>([]);
    const [metrics, setMetrics] = useState<RecordValue | null>(null);
    const [lookup, setLookup] = useState<ConnectionSnapshot | null>(null);
    const [lookingUp, setLookingUp] = useState(false);
    const [inventoryLoading, setInventoryLoading] = useState(true);
    const lookupRequest = useRef<AbortController | null>(null);
    const disconnectPending = useRef(false);
    const [error, setError] = useState("");
    const [statusError, setStatusError] = useState("");
    const [receiptTimedOut, setReceiptTimedOut] = useState(false);
    const [receiptRevision, setReceiptRevision] = useState(0);
    const [submitting, setSubmitting] = useState(false);
    const [refreshCount, setRefreshCount] = useState(0);
    const selection = target.trim();
    const validSelection = (scope === "account" ? /^[1-9]\d{0,9}$/ : /^[a-f0-9]{32}$/).test(selection);
    useEffect(() => () => lookupRequest.current?.abort(), []);

    function clearLookup() {
        lookupRequest.current?.abort();
        lookupRequest.current = null;
        setLookup(null);
        setLookingUp(false);
    }
    async function findConnections() {
        if (!validSelection) return;
        clearLookup();
        const controller = new AbortController();
        const { signal } = controller;
        lookupRequest.current = controller;
        setLookingUp(true);
        setError("");
        const params = new URLSearchParams({ [scope === "account" ? "user_id" : "device_id"]: selection });
        try {
            const data = await readConnections(`${endpoint}/lookup?${params}`, signal);
            if (!signal.aborted) setLookup(data);
        } catch (err) {
            if (!signal.aborted) setError((err as Error).message);
        } finally {
            if (lookupRequest.current === controller) {
                lookupRequest.current = null;
                setLookingUp(false);
            }
        }
    }
    const load = useCallback(
        async (signal: AbortSignal) => {
            setInventoryLoading(true);
            setError("");
            let hasInventory = false;
            try {
                const inventory = await readConnections(endpoint, signal);
                if (signal.aborted) return;
                hasInventory = true;
                setNodes(inventory.items);
                setMetrics(inventory.metrics || null);
                if (
                    inventory.items.some(
                        (node: ConnectionNode) =>
                            String(node.id) === server &&
                            node.status === "ready",
                    )
                ) {
                    const data = await readConnections(`${endpoint}/nodes/${server}`, signal);
                    if (!signal.aborted) setSnapshot(data);
                } else {
                    setSnapshot(null);
                }
            } catch (e) {
                if (!signal.aborted) {
                    if (!hasInventory) {
                        setNodes([]);
                        setMetrics(null);
                    }
                    setSnapshot(null);
                    setError((e as Error).message);
                }
            } finally {
                if (!signal.aborted) setInventoryLoading(false);
            }
        },
        [endpoint, server],
    );
    useEffect(() => {
        const controller = new AbortController();
        void load(controller.signal);
        return () => controller.abort();
    }, [load, refreshCount]);
    useEffect(() => {
        if (!batch?.id) return;
        const id = batch.id;
        const controller = new AbortController();
        let timer: number;
        const deadline = Date.now() + 130_000;
        setReceiptTimedOut(false);
        async function poll() {
            try {
                const response = await readConnections(`${endpoint}/disconnect/${id}`, controller.signal);
                if (controller.signal.aborted) return;
                setStatusError("");
                setResults(response.items);
                if (
                    !response.items.some((item: DisconnectResult) =>
                        ["queued", "dispatched", "unknown"].includes(
                            item.status,
                        ),
                    )
                ) {
                    setRefreshCount((value) => value + 1);
                    return;
                }
            } catch (e) {
                if (controller.signal.aborted) return;
                setStatusError((e as Error).message);
            }
            if (Date.now() < deadline) timer = window.setTimeout(poll, 5000);
            else setReceiptTimedOut(true);
        }
        void poll();
        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [batch?.id, endpoint, receiptRevision]);
    async function disconnect(body: object, targetLabel: string) {
        if (disconnectPending.current || !window.confirm(`断开${targetLabel}的代理连接？客户端仍可重连。`)) return;
        disconnectPending.current = true;
        setSubmitting(true);
        setError("");
        setStatusError("");
        try {
            const data = await request(`${endpoint}/disconnect`, {
                method: "POST", body: JSON.stringify(body), signal: AbortSignal.timeout(30000),
            });
            clearLookup();
            setResults([]);
            setReceiptTimedOut(false);
            setBatch(data);
        } catch (e) {
            setError(e instanceof DOMException && e.name === "TimeoutError"
                ? "提交超时，断连命令可能已排队。请先刷新连接状态，避免重复断连。"
                : (e as Error).message);
        } finally {
            disconnectPending.current = false;
            setSubmitting(false);
        }
    }
    return (
        <section className="panel">
            <div className="panel-head">
                <div>
                    <h2>在线连接</h2>
                    <p>
                        仅显示节点最近上报的代理流。覆盖范围和采样时间随节点状态变化。
                    </p>
                </div>
                <Button
                    variant="outline"
                    disabled={inventoryLoading}
                    onClick={() => {
                        clearLookup();
                        setRefreshCount((value) => value + 1);
                    }}
                >
                    刷新
                </Button>
            </div>
            {error && <p role="alert">{error}</p>}
            {inventoryLoading && <p role="status">正在读取节点快照…</p>}
            {!inventoryLoading && !error && !nodes.length && <p className="empty">当前没有已登记节点。</p>}
            {metrics && (
                <p>
                    节点覆盖 {number(metrics.covered_nodes)} /{" "}
                    {number(metrics.total_nodes)} · 登记设备 {number(metrics.registered_devices)} ·{" "}
                    {metrics.online_connections == null ? "已观测连接" : "在线连接"}{" "}
                    {number(metrics.online_connections ?? metrics.observed_connections)} ·{" "}
                    {metrics.online_users == null ? "已观测用户" : "在线用户"}{" "}
                    {number(metrics.online_users ?? metrics.observed_users)} ·{" "}
                    {metrics.online_devices == null ? "已观测在线设备" : "在线设备"}{" "}
                    {number(metrics.online_devices ?? metrics.observed_devices)}
                </p>
            )}
            <div><ResponsiveTable label="节点在线快照">
                <table>
                    <thead>
                        <tr>
                            <th>节点</th>
                            <th>协议</th>
                            <th>连接采集</th>
                            <th>数据来源</th>
                            <th>代理流</th>
                            <th>快照时间</th>
                            <th>操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        {nodes.map((node) => (
                            <tr key={node.id}>
                                <td>{node.name}</td>
                                <td>{node.protocol}</td>
                                <td>{connectionStatus[node.status]}</td>
                                <td>{node.source || "未知"}</td>
                                <td>{number(node.count)}</td>
                                <td>{date(node.reported_at)}</td>
                                <td>
                                    <Button
                                        variant="outline"
                                        disabled={node.status !== "ready" || inventoryLoading}
                                        onClick={() => {
                                            const next = String(node.id);
                                            if (next === server)
                                                setRefreshCount(
                                                    (value) => value + 1,
                                                );
                                            else {
                                                setSnapshot(null);
                                                setServer(next);
                                            }
                                        }}
                                    >
                                        查看连接
                                    </Button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table></ResponsiveTable>
            </div>
            {nodes.some((node) => node.status === "ready") && (
                <form
                    className="toolbar wrap connection-actions"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!validSelection) return;
                        void disconnect(
                            scope === "account"
                                ? { scope, user_id: selection }
                                : { scope, device_id: selection },
                            `${scope === "account" ? "用户" : "设备"} ${selection}`,
                        );
                    }}
                >
                    <label>
                        断连范围
                        <select
                            value={scope}
                            onChange={(event) => {
                                setScope(
                                    event.target.value === "device"
                                        ? "device"
                                        : "account",
                                );
                                setTarget("");
                                clearLookup();
                            }}
                        >
                            <option value="account">账号</option>
                            <option value="device">设备</option>
                        </select>
                    </label>
                    <label>
                        {scope === "account" ? "用户 ID" : "设备 ID"}
                        <input
                            value={target}
                            onChange={(event) => {
                                setTarget(event.target.value);
                                clearLookup();
                            }}
                            inputMode={scope === "account" ? "numeric" : "text"}
                            maxLength={scope === "account" ? 10 : 32}
                            autoComplete="off"
                            spellCheck={false}
                            required
                            pattern={
                                scope === "account"
                                    ? "[1-9][0-9]{0,9}"
                                    : "[a-f0-9]{32}"
                            }
                        />
                    </label>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={!validSelection || submitting || lookingUp}
                        onClick={() => void findConnections()}
                    >
                        {lookingUp ? "查询中…" : "查询匹配连接"}
                    </Button>
                    <Button type="submit" disabled={!validSelection || submitting}>
                        断开匹配连接
                    </Button>
                </form>
            )}
            {([snapshot, lookup] as (ConnectionSnapshot | null)[]).map(
                (view, index) =>
                    view && (
                        <div key={index}>
                            <h3>
                                {index === 0
                                    ? `${nodes.find((node) => String(node.id) === server)?.name || "节点"} · 连接快照`
                                    : `${scope === "account" ? "用户" : "设备"} ${selection} · 匹配结果`}
                            </h3>
                            <p>
                                {index === 0
                                    ? `${date(view.reported_at)} · ${view.source || "来源未知"}`
                                    : `完整采集节点覆盖 ${number(view.covered_nodes)} / ${number(view.total_nodes)}`}{" "}
                                · 显示 {view.items.length} / {view.count} 条
                                {view.truncated ? "，结果已截断" : ""}
                            </p>
                            {view.snapshot_truncated && (
                                <p role="status">兼容节点仅上报部分连接明细，筛选结果可能不完整。</p>
                            )}
                            {view.items.length === 0 ? <p className="empty">已上报的明细中没有匹配的连接。</p> : <div><ResponsiveTable label="连接快照结果">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>节点 / 核心</th>
                                            <th>连接 ID</th>
                                            <th>用户 / 设备</th>
                                            <th>目标</th>
                                            <th>传输 / 状态</th>
                                            <th>开始 / 最近</th>
                                            <th>已测上传 / 下载</th>
                                            <th>操作</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {view.items.map((item) => {
                                            const nodeId = item.node_id ?? (index === 0 ? Number(server) : 0);
                                            return (
                                            <tr
                                                key={`${nodeId}-${item.connection_id}`}
                                            >
                                                <td>
                                                    {item.node_name ||
                                                        nodes.find(
                                                            (n) =>
                                                                n.id === nodeId,
                                                        )?.name ||
                                                        "—"}
                                                    <small>
                                                        {item.core_type ||
                                                            "核心未知"}
                                                    </small>
                                                    {index !== 0 && item.reported_at != null && <small>快照 {date(item.reported_at)}</small>}
                                                </td>
                                                <td>
                                                    <code>
                                                        {item.connection_id}
                                                    </code>
                                                </td>
                                                <td>
                                                    {item.user_id}
                                                    <small>
                                                        {item.device_id ||
                                                            "设备未知"}
                                                    </small>
                                                </td>
                                                <td>
                                                    {item.destination ||
                                                        "目标未知"}
                                                    <small>
                                                        {item.destination_ip ||
                                                            ""}
                                                    </small>
                                                </td>
                                                <td>
                                                    {item.network?.toUpperCase() ||
                                                        "—"}
                                                    <small>
                                                        {item.connection_status ||
                                                            "状态未知"}
                                                    </small>
                                                </td>
                                                <td>
                                                    {date(item.start_time)}
                                                    <small>
                                                        {date(item.last_seen)}
                                                    </small>
                                                </td>
                                                <td>
                                                    {bytes(item.upload_bytes)} /{" "}
                                                    {bytes(item.download_bytes)}
                                                </td>
                                                <td>
                                                    <Button
                                                        variant="outline"
                                                        disabled={submitting || !nodeId || (index === 0 && inventoryLoading)}
                                                        onClick={() =>
                                                            void disconnect({
                                                                scope: "connection",
                                                                server_id: nodeId,
                                                                connection_id:
                                                                    item.connection_id,
                                                            }, `连接 ${item.connection_id}`)
                                                        }
                                                    >
                                                        断开此连接
                                                    </Button>
                                                </td>
                                            </tr>
                                            );
                                        })}
                                    </tbody>
                                </table></ResponsiveTable>
                            </div>}
                        </div>
                    ),
            )}
            {batch && (
                <div aria-live="polite">
                    <h3>断连结果</h3>
                    <p>
                        已排队 {batch.queued} 个节点 · 未接入协议{" "}
                        {batch.unsupported} 个节点
                    </p>
                    {statusError && (
                        <p role="alert">回执读取失败。{statusError}</p>
                    )}
                    {receiptTimedOut && <div className="toolbar wrap">
                        <span role="status">等待回执已超时，节点执行结果仍待确认。</span>
                        <Button variant="outline" onClick={() => setReceiptRevision((value) => value + 1)}>继续查询回执</Button>
                    </div>}
                    <ul>
                        {[...batch.unavailable, ...results].map((item) => (
                            <li key={item.server_id}>
                                {nodes.find(
                                    (node) => node.id === item.server_id,
                                )?.name || `节点 ${item.server_id}`}{" "}
                                · {connectionStatus[item.status] || item.status}
                                {item.matched != null &&
                                    ` · 匹配 ${item.matched}，确认 ${item.confirmed}，复查仍在 ${item.remaining ?? "未知"}`}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </section>
    );
}

function App() {
    const [logged, setLogged] = useState(!!sessionStorage.getItem(sessionKey));
    const [signingOut, setSigningOut] = useState(false);
    const [navOpen, setNavOpen] = useState(false);
    const navTrigger = useRef<HTMLButtonElement>(null);
    const [requestedSection, setSection] = useState<Section>(() => {
        const section = new URLSearchParams(window.location.search).get("section");
        if (section === "subscriptions") return "users"; // Preserve old bookmarks to the merged user page.
        return section && Object.hasOwn(labels, section) ? section as Section : "overview";
    });
    const { data: adminSession, error: adminSessionError, retry: retrySession } =
        useScopedRead<AdminSession>(logged && !signingOut ? "vasmax/admin-session" : null, adminRequest);
    const allowedSections = adminSession?.sections ?? (adminSession?.role === "full"
        ? (Object.keys(labels) as Section[]).filter((section) => section !== "setup" || adminSession.initial_setup_pending) : []);
    const section = allowedSections.includes(requestedSection) ? requestedSection : allowedSections[0];
    const fullAccess = adminSession?.role === "full";
    const [nodeDetailsId, setNodeDetailsId] = useState<number | null>(null);
    const [nodeSearch, setNodeSearch] = useState("");
    const [nodePage, setNodePage] = useState(1);
    const [connectionTarget, setConnectionTarget] = useState("");
    const [connectionBatch, setConnectionBatch] =
        useState<DisconnectBatch | null>(null);
    const [message, setMessage] = useState("");
    const [error, setError] = useState("");
    const [busy, setBusy] = useState(false);
    const [query, setQuery] = useState("");
    const [queryDraft, setQueryDraft] = useState("");
    const [stateFilter, setStateFilter] = useState("");
    const [page, setPage] = useState(1);
    const [sort, setSort] = useState("id");
    const [direction, setDirection] = useState("desc");
    const [detailId, setDetailId] = useState<number | null>(null);
    const [detailRevision, setDetailRevision] = useState(0);
    const [detailDevicePage, setDetailDevicePage] = useState(1);
    const [devicePolicy, setDevicePolicy] = useState<RecordValue | null>(null);
    const [accountAction, setAccountAction] = useState<AccountAction | null>(null);
    const [auditResult, setAuditResult] = useState<(AuditResult & { filters: string }) | null>(null);
    const auditRequest = useRef<AbortController | null>(null);
    const [auditServer, setAuditServer] = useState("");
    const [auditUser, setAuditUser] = useState("");
    const [auditDomain, setAuditDomain] = useState("");
    const auditFilters = new URLSearchParams({ server_id: auditServer });
    if (auditUser) auditFilters.set("user_id", auditUser);
    if (auditDomain.trim()) auditFilters.set("domain", auditDomain.trim());
    const currentAudit = auditResult?.filters === auditFilters.toString() ? auditResult : null;
    const [flowDomainPeriod, setFlowDomainPeriod] = useState("daily");
    const [flowDomainPage, setFlowDomainPage] = useState(1);
    const [flowDomainDevice, setFlowDomainDevice] = useState("");
    const [flowDomainCore, setFlowDomainCore] = useState("");
    const [flowDomainData, setFlowDomainData] = useState<RecordValue | null>(
        null,
    );
    const [flowDomainQuery, setFlowDomainQuery] = useState<URLSearchParams | null>(null);
    const [flowDomainLoading, setFlowDomainLoading] = useState(false);
    const flowDomainRequest = useRef<AbortController | null>(null);
    const detailTarget = useRef<number | null>(null);
    const [readRevision, setReadRevision] = useState(0);
    const [directoryPage, setDirectoryPage] = useState(1);
    const [directoryUser, setDirectoryUser] = useState("");
    const [logPage, setLogPage] = useState(1);
    const [logFilter, setLogFilter] = useState({ q: "", method: "", direction: "desc" });
    const [nodeKey, setNodeKey] = useState<{ key: string; id: string | null; path: string; name: string } | null>(
        null,
    );
    const writing = useRef(false);
    const run = useCallback(async (fn: () => Promise<any>, success = "") => {
        if (writing.current) return undefined;
        writing.current = true;
        setError("");
        setMessage("");
        setBusy(true);
        try {
            const result = await fn();
            if (success) setMessage(success);
            return result;
        } catch (e) {
            if (!(e instanceof DOMException && e.name === "AbortError")) setError((e as Error).message);
            return undefined;
        } finally {
            writing.current = false;
            setBusy(false);
        }
    }, []);
    const loadDetail = (id: number, select = false) => {
        if (select) {
            detailTarget.current = id;
            setDetailId(id);
            setDetailDevicePage(1);
            setDevicePolicy(null);
        } else if (detailTarget.current !== id) {
            return;
        }
        setDetailRevision((n) => n + 1);
    };
    const accountSection = section === "users";
    const userQuery = new URLSearchParams({
        q: query, state: stateFilter, page: String(page), per_page: "20", sort, direction,
    });
    const usersRead = useScopedRead<{ items: RecordValue[]; total: number; page: number; per_page: number }>(
        logged && accountSection && detailId === null ? `vasmax/users?${userQuery}` : null, adminRequest, readRevision,
    );
    const list = usersRead.data;
    const detailRead = useScopedRead<RecordValue>(logged && accountSection && detailId !== null ? `vasmax/users/${detailId}` : null,
        adminRequest, detailRevision);
    const detail = detailRead.data;
    const policyRead = useScopedRead<RecordValue>(detail ? `vasmax/users/${detail.id}/flow-policy` : null, adminRequest, detailRevision);
    const accountPolicy = policyRead.data;
    const devicesRead = useScopedRead<{ items: RecordValue[]; page: number; has_more: boolean }>(
        detail && !detail.is_admin && !detail.is_staff
            ? `user/${detail.id}/devices?page=${detailDevicePage}&per_page=20` : null, adminRequest, detailRevision,
    );
    const devices = devicesRead.data?.items ?? [];
    const deviceParams = new URLSearchParams();
    for (const device of devices) deviceParams.append("device_ids[]", device.id);
    const deviceTrafficRead = useScopedRead<{ devices: RecordValue[] }>(
        detail && devices.length ? `user/${detail.id}/devices/traffic?${deviceParams}` : null, adminRequest, detailRevision,
    );
    const deviceTraffic: Record<string, RecordValue> = Object.fromEntries(
        (deviceTrafficRead.data?.devices ?? []).map((item) => [item.device_id, item]),
    );
    useEffect(() => {
        if (devicesRead.data && !devicesRead.data.items.length && devicesRead.data.page > 1) {
            setDetailDevicePage(devicesRead.data.page - 1);
        }
    }, [devicesRead.data]);
    const directorySection = fullAccess && (section === "devices" || section === "security") ? section : null;
    const directoryQuery = directorySection ? String(new URLSearchParams({ page: String(directoryPage), ...(directoryUser ? { user_id: directoryUser } : {}) })) : "";
    const directoryRead = useScopedRead<RecordValue>(
        logged && directorySection ? `vasmax/${directorySection}?${directoryQuery}` : null, adminRequest, readRevision,
    );
    const directory = directoryRead.data;
    const logQuery = section === "operations" ? String(new URLSearchParams({ page: String(logPage), ...logFilter })) : "";
    const operationsRead = useScopedRead<RecordValue>(
        logged && logQuery ? `vasmax/operations?${logQuery}` : null, adminRequest, readRevision,
    );
    const operations = operationsRead.data;
    const nodesRead = useScopedRead<RecordValue[] | { items: RecordValue[] }>(
        logged && section === "nodes" ? "vasmax/nodes" : null, adminRequest, readRevision,
    );
    const settingsRead = useScopedRead<RecordValue>(
        logged && section === "settings" ? "vasmax/settings" : null, adminRequest, readRevision,
    );
    const nodes = Array.isArray(nodesRead.data) ? nodesRead.data : nodesRead.data?.items ?? [];
    const settings = settingsRead.data;
    const reading = nodesRead.pending || settingsRead.pending;
    const readError = nodesRead.error || settingsRead.error;
    useEffect(() => () => {
        flowDomainRequest.current?.abort();
        auditRequest.current?.abort();
    }, []);
    const closeDetail = () => {
        detailTarget.current = null;
        setDetailId(null);
        setDetailDevicePage(1);
        setDevicePolicy(null);
    };
    const openDetail = (id: number) => {
        setError("");
        loadDetail(id, true);
    };
    const domainDraft = new URLSearchParams({ period: flowDomainPeriod });
    if (auditUser) domainDraft.set("user_id", auditUser);
    if (auditServer) domainDraft.set("server_id", auditServer);
    if (flowDomainDevice) domainDraft.set("device_id", flowDomainDevice);
    if (flowDomainCore) domainDraft.set("core", flowDomainCore);
    const domainFilterFields = ["period", "user_id", "server_id", "device_id", "core"];
    const domainMatches = flowDomainQuery !== null
        && domainFilterFields.every((key) => domainDraft.get(key) === flowDomainQuery.get(key));

    async function fetchDomainPage(nextPage: number, fresh = false) {
        const params = fresh ? new URLSearchParams(domainDraft) : flowDomainQuery && new URLSearchParams(flowDomainQuery);
        if (!params) return;
        params.set("per_page", "50");
        params.set("page", String(nextPage));
        flowDomainRequest.current?.abort();
        const controller = new AbortController();
        const { signal } = controller;
        flowDomainRequest.current = controller;
        setFlowDomainLoading(true);
        setError("");
        try {
            const data = await adminRequest(`vasmax/flows/domains?${params}`, { signal });
            if (signal.aborted) return;
            params.set("period_to", data.period_to);
            setFlowDomainQuery(params);
            setFlowDomainPage(nextPage);
            setFlowDomainData(data);
        } catch (err) {
            if (!signal.aborted) setError((err as Error).message);
        } finally {
            if (!signal.aborted) setFlowDomainLoading(false);
        }
    }
    async function fetchAuditPage(page: number, useCurrentWindow = false) {
        const params = new URLSearchParams(auditFilters);
        params.set("page", String(page));
        if (useCurrentWindow && currentAudit) {
            params.set("from", String(currentAudit.window.from));
            params.set("to", String(currentAudit.window.to));
        }
        await run(async () => {
            setAuditResult(null);
            const controller = new AbortController();
            auditRequest.current = controller;
            try {
                const response = await fetchResponse(`${prefix}/server/vasmax/audit?${params}`, { signal: controller.signal });
                const result: AuditResult = await response.json();
                if (!controller.signal.aborted) setAuditResult({ ...result, filters: auditFilters.toString() });
            } finally {
                if (auditRequest.current === controller) auditRequest.current = null;
            }
        });
    }
    async function action(
        url: string,
        body: object,
        confirmation: string,
        success: string,
        method = "POST",
    ) {
        if (!window.confirm(confirmation)) return;
        await run(async () => {
            const result = await send(url, body, method);
            setReadRevision((n) => n + 1);
            if (detail) loadDetail(detail.id);
            if (result?.node_sync_failed) {
                throw new Error(result.status === "enabled"
                    ? "设备已保存，有节点报告应用失败。请检查节点配置。"
                    : "有节点报告撤销失败，旧凭证可能仍有效。请检查节点。");
            }
            setMessage(success);
        });
    }
    async function saveAccount(action: AccountAction, data: RecordValue) {
        const success = action.kind === "reset" ? "密码已重置，请妥善保存新密码。"
            : action.kind === "create" ? "账号已创建，请妥善保存初始密码。节点应用状态需另行确认。"
            : "账号资料已保存，节点应用状态需另行确认。";
        await run(async () => {
            if (action.kind === "reset") {
                const result = await send(prefix + "/user/resetPassword", data);
                if (result?.requires_login !== true) throw new Error("服务端未确认密码已重置，请核对后再重试。");
            } else if (action.kind === "edit") {
                const id = Number(action.user.id);
                if (!Number.isSafeInteger(id) || id <= 0) throw new Error("账号编号无效，请重新读取。");
                await send(prefix + "/vasmax/users/" + id, data, "PATCH");
                loadDetail(id);
            } else {
                const result = await send(prefix + "/user/create", data);
                if (!Number.isSafeInteger(result?.id) || result.id < 1) throw new Error("服务端未确认账号已创建，请刷新用户列表核对。");
                setReadRevision((n) => n + 1);
            }
            setAccountAction(null);
        }, success);
    }
    const clearLogin = async () => {
        const token = sessionStorage.getItem(sessionKey);
        sessionStorage.removeItem(sessionKey);
        sessionStorage.removeItem(sessionExpiredKey);
        localStorage.removeItem("XBOARD_ACCESS_TOKEN");
        setSigningOut(true);
        if (token) {
            try {
                const revoked = await request("/api/v1/passport/auth/logout", {
                    method: "POST", headers: { Authorization: token }, signal: AbortSignal.timeout(8000),
                }, false);
                sessionStorage.setItem(logoutResultKey, revoked === true ? "confirmed" : "unconfirmed");
            } catch {
                sessionStorage.setItem(logoutResultKey, "unconfirmed");
            }
        }
        window.location.reload();
    };
    const openAccount = (target: AccountAction | null) => {
        setError("");
        setMessage("");
        setAccountAction(target);
    };
    if (signingOut) return <div className="login-screen"><p role="status">本机登录已清除，正在确认服务端注销…</p></div>;
    if (!logged) return <Login onLogin={() => setLogged(true)} />;
    if (!adminSession || !section) {
        return <div className="login-screen"><section className="panel">
            <h1>管理中心</h1>
            {adminSessionError || adminSession ? <>
                <p role="alert">{adminSessionError || "当前账号没有管理页面权限。"}</p>
                <div className="inline-actions">
                    <Button variant="outline" onClick={retrySession}>重试</Button>
                    <Button onClick={() => void clearLogin()}>返回登录</Button>
                </div>
            </> : <p role="status">正在验证管理权限…</p>}
        </section></div>;
    }
    const changeSection = (s: Section) => {
        if (navOpen) document.getElementById("vasmax-admin-content")?.focus();
        setNavOpen(false);
        setDirectoryPage(1);
        setDirectoryUser("");
        setSection(s);
        const url = new URL(window.location.href);
        url.searchParams.set("section", s);
        window.history.replaceState(window.history.state, "", url);
        setNodeDetailsId(null);
        closeDetail();
        flowDomainRequest.current?.abort();
        setFlowDomainLoading(false);
        auditRequest.current?.abort();
        setAuditResult(null);
        openAccount(null);
    };
    const visibleNodes = nodes.filter((item) => `${item.name} ${item.id} ${item.type}`.toLowerCase().includes(nodeSearch.trim().toLowerCase()));
    const currentNodePage = Math.min(nodePage, Math.max(1, Math.ceil(visibleNodes.length / 20)));
    const group = navigationGroups.find(({ sections, advanced }) => sections.includes(section) || advanced?.includes(section));
    const groupPages = group?.sections.filter((item) => allowedSections.includes(item)) ?? [];
    const advancedPages = group?.advanced?.filter((item) => allowedSections.includes(item)) ?? [];
    const pageButton = (item: Section) => <button key={item} type="button"
        aria-current={section === item ? "page" : undefined}
        onClick={() => changeSection(item)}>{labels[item]}</button>;
    return (
        <div className="shell">
            <a href="#vasmax-admin-content" className="skip-link">跳到主要内容</a>
            <aside className="sidebar" data-nav-open={navOpen} onKeyDown={(event) => {
                if (event.key === "Escape" && navOpen) {
                    event.preventDefault();
                    setNavOpen(false);
                    navTrigger.current?.focus();
                }
            }}>
                <div className="sidebar-heading">
                    <div className="brand">
                        <span className="brandmark" aria-hidden="true">V</span>
                        <span><strong>VasmaX</strong><small>管理中心</small></span>
                    </div>
                    <button ref={navTrigger} type="button" className="nav-toggle" aria-expanded={navOpen}
                        aria-controls="vasmax-admin-nav" onClick={() => setNavOpen((open) => !open)}>
                        {navOpen ? "收起" : "菜单"}
                    </button>
                </div>
                <nav id="vasmax-admin-nav" aria-label="管理导航">
                    {navigationGroups.map(({ label, sections, advanced }) => {
                        const visible = [...sections, ...(advanced ?? [])].filter((item) => allowedSections.includes(item));
                        const selected = visible.includes(section);
                        if (!visible.length) return null;
                        return <button key={label} type="button" className={selected ? "active" : ""}
                            aria-current={selected ? "true" : undefined} onClick={() => changeSection(visible[0])}>
                            <span className="nav-indicator" aria-hidden="true" />{label}
                        </button>;
                    })}
                    <div className="sidebar-foot">
                        <button type="button" onClick={() => void clearLogin()}>退出登录</button>
                    </div>
                </nav>
            </aside>
            <main id="vasmax-admin-content" tabIndex={-1}>
                <header className="workspace-header">
                    <div>
                        <p className="workspace-code">{group?.label ?? "管理中心"}</p>
                        <h1>{labels[section]}</h1>
                        <p className="workspace-description">{sectionDescriptions[section]}</p>
                    </div>
                </header>
                {groupPages.length > 1 && <nav className="workspace-tabs" aria-label={(group?.label ?? "管理") + "子导航"}>
                    {groupPages.map(pageButton)}
                </nav>}
                {!!advancedPages.length && <details className="workspace-advanced" open={advancedPages.includes(section) || undefined}>
                    <summary>高级工具</summary>
                    <nav className="workspace-tabs" aria-label="高级工具">{advancedPages.map(pageButton)}</nav>
                </details>}
                {section === "setup" && <InitialSetup request={adminRequest} onNodes={() => changeSection("nodes")}
                    onCreateUser={(planId) => { changeSection("users"); openAccount({ kind: "create", planId }); }} />}
                {section === "maintenance" && <VpsMaintenance request={adminRequest} />}
                {!accountAction && error && (
                    <div className="alert error" role="alert">
                        {error}
                    </div>
                )}
                {message && (
                    <div className="alert success" role="status">
                        {message}
                    </div>
                )}
                {readError && <div className="alert error" role="alert">
                    {readError} <Button variant="outline" onClick={() => setReadRevision((n) => n + 1)}>重试读取</Button>
                </div>}
                {(busy || reading) && <div className="progress" role="status">正在处理…</div>}
                {section === "administrators" && <AdminRoles request={adminRequest} />}
                {section === "plans" && <PlansPage request={adminRequest} />}
                {section === "plugins" && <PluginsPage request={adminRequest} />}
                {section === "config" && <SystemConfigPage request={adminRequest} />}
                {fullAccess && section === "notices" && <NoticesPage request={adminRequest} />}
                <DashboardPages section={section === "overview" || section === "traffic" ? section : null}
                    request={adminRequest} canOpenNodes={allowedSections.includes("nodes")}
                    onOpenNodes={() => changeSection("nodes")} canOpenTraffic={allowedSections.includes("traffic")}
                    onOpenTraffic={() => changeSection("traffic")} />
                {accountSection && detailId === null && (
                        <>
                            <form className="toolbar wrap" onSubmit={(event) => {
                                event.preventDefault();
                                setQuery(queryDraft.trim());
                                setPage(1);
                            }}>
                                <input
                                    type="search"
                                    aria-label="搜索用户"
                                    placeholder="搜索用户名或邮箱"
                                    maxLength={100}
                                    value={queryDraft}
                                    onChange={(e) => setQueryDraft(e.target.value)}
                                />
                                <Button type="submit" variant="outline">搜索</Button>
                                <select
                                    aria-label="用户状态"
                                    value={stateFilter}
                                    onChange={(e) => {
                                        setStateFilter(e.target.value);
                                        setPage(1);
                                    }}
                                >
                                    <option value="">全部状态</option>
                                    {[
                                        "active",
                                        "suspended",
                                        "banned",
                                        "closed",
                                        "expired",
                                    ].map((x) => (
                                        <option key={x} value={x}>
                                            {stateLabel(x)}
                                        </option>
                                    ))}
                                </select>
                                <select
                                    aria-label="排序字段"
                                    value={sort}
                                    onChange={(e) => { setSort(e.target.value); setPage(1); }}
                                >
                                    <option value="id">编号</option>
                                    <option value="username">用户名</option>
                                    <option value="expired_at">有效期</option>
                                    <option value="created_at">创建时间</option>
                                </select>
                                <select
                                    aria-label="排序方向"
                                    value={direction}
                                    onChange={(e) => { setDirection(e.target.value); setPage(1); }}
                                >
                                    <option value="desc">降序</option>
                                    <option value="asc">升序</option>
                                </select>
                                <Button
                                    type="button"
                                    onClick={() => openAccount({ kind: "create" })}
                                >
                                    添加用户
                                </Button>
                            </form>
                            {usersRead.pending && <p className="progress" role="status">正在读取当前筛选结果…</p>}
                            {usersRead.error && <div className="alert error" role="alert">
                                用户列表读取失败：{usersRead.error}{" "}
                                <Button variant="outline" onClick={usersRead.retry}>重试此筛选</Button>
                            </div>}
                            {list && <>
                            <section className="panel"><ResponsiveTable label="用户列表">
                                <table className="mobile-cards" role="table" aria-label="用户列表">
                                    <thead role="rowgroup">
                                        <tr role="row">
                                            <th scope="col" role="columnheader">用户</th>
                                            <th scope="col" role="columnheader">状态</th>
                                            <th scope="col" role="columnheader">有效期</th>
                                            <th scope="col" role="columnheader">已用流量</th>
                                            <th scope="col" role="columnheader">设备上限</th>
                                            <th scope="col" role="columnheader">操作</th>
                                        </tr>
                                    </thead>
                                    <tbody role="rowgroup">
                                        {list.items?.map((u: RecordValue) => (
                                            <tr role="row" key={u.id}>
                                                <td role="cell">
                                                    <strong>
                                                        {u.username ||
                                                            u.email ||
                                                            `用户 ${u.id}`}
                                                    </strong>
                                                    <small>
                                                        {u.email ||
                                                            `ID ${u.id}`}
                                                    </small>
                                                </td>
                                                <td role="cell"><span className="mobile-cell-label" aria-hidden="true">状态</span>{stateLabel(u.state)}</td>
                                                <td role="cell"><span className="mobile-cell-label" aria-hidden="true">有效期</span>{date(u.expired_at)}</td>
                                                <td role="cell"><span className="mobile-cell-label" aria-hidden="true">已用流量</span>
                                                    {combinedBytes(u.u, u.d)}
                                                </td>
                                                <td role="cell"><span className="mobile-cell-label" aria-hidden="true">设备上限</span>
                                                    {number(u.device_limit)}
                                                </td>
                                                <td role="cell"><span className="mobile-cell-label" aria-hidden="true">操作</span>
                                                    <Button
                                                        variant="outline"
                                                        onClick={() => openDetail(u.id)}
                                                    >
                                                        查看
                                                    </Button>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table></ResponsiveTable>
                                {!list.items.length && (
                                    <p className="empty">没有匹配的用户</p>
                                )}
                            </section>
                            <div className="pagination">
                                <span>共 {number(list.total)} 位用户</span>
                                <Button
                                    variant="outline"
                                    disabled={page <= 1}
                                    onClick={() => setPage(page - 1)}
                                >
                                    上一页
                                </Button>
                                <span>第 {list.page} 页</span>
                                <Button
                                    variant="outline"
                                    disabled={
                                        page * list.per_page >= list.total
                                    }
                                    onClick={() => setPage(page + 1)}
                                >
                                    下一页
                                </Button>
                            </div>
                            </>}
                        </>
                    )}
                {accountSection && detailId !== null && !detail && (
                    <section className="panel">
                        <Button variant="ghost" onClick={closeDetail}>← 返回用户列表</Button>
                        {detailRead.pending && <p role="status">正在读取账号资料…</p>}
                        {detailRead.error && <div className="alert error" role="alert">
                            账号资料读取失败：{detailRead.error}{" "}
                            <Button variant="outline" onClick={detailRead.retry}>重试账号</Button>
                        </div>}
                    </section>
                )}
                {accountSection && detail && <UserDetail detail={detail} accountPolicy={accountPolicy}
                    policyRead={policyRead} devicesRead={devicesRead} deviceTrafficRead={deviceTrafficRead}
                    devices={devices} deviceTraffic={deviceTraffic} detailDevicePage={detailDevicePage}
                    setDetailDevicePage={setDetailDevicePage}
                    prefix={prefix} request={request} send={send} action={action} run={run}
                    closeDetail={closeDetail} onChanged={() => loadDetail(detail.id)}
                    onDevicePolicy={setDevicePolicy} onMessage={setMessage}
                    onConnections={() => { setConnectionTarget(String(detail.id)); changeSection("online"); }}
                    onAudit={() => { setAuditUser(String(detail.id)); changeSection("audit"); }}
                    onEdit={() => openAccount({ kind: "edit", user: detail })}
                    onResetPassword={() => openAccount({ kind: "reset", id: detail.id })}
                />}
                {section === "online" && (
                    <OnlineConnections
                        initialAccount={connectionTarget}
                        batch={connectionBatch}
                        setBatch={setConnectionBatch}
                    />
                )}
                {section === "nodes" && <NodeShareLink />}
                {section === "nodes" && nodeDetailsId !== null && <NodeDetails
                    key={nodeDetailsId} id={nodeDetailsId} request={adminRequest} editable={fullAccess}
                    onChanged={() => setReadRevision((n) => n + 1)} onClose={() => setNodeDetailsId(null)}
                />}
                {section === "nodes" && nodesRead.data && (
                    <section className="panel">
                        <div className="panel-head">
                            <div>
                                <h2>节点状态</h2>
                                <p>心跳和配置应用分别统计。</p>
                            </div>
                            <Button
                                variant="outline"
                                onClick={() => setReadRevision((n) => n + 1)}
                            >
                                刷新
                            </Button>
                        </div>
                        <div className="toolbar">
                            <label>搜索节点 <input value={nodeSearch} onChange={(e) => { setNodeSearch(e.target.value); setNodePage(1); }} /></label>
                        </div>
                        <div><ResponsiveTable label="节点列表">
                            <table className="mobile-cards" role="table" aria-label="节点列表">
                                <thead role="rowgroup">
                                    <tr role="row">
                                        <th scope="col" role="columnheader">节点</th>
                                        <th scope="col" role="columnheader">协议</th>
                                        <th scope="col" role="columnheader">最近心跳</th>
                                        <th scope="col" role="columnheader">应用状态</th>
                                        <th scope="col" role="columnheader">操作</th>
                                    </tr>
                                </thead>
                                <tbody role="rowgroup">
                                    {visibleNodes.slice((currentNodePage - 1) * 20, currentNodePage * 20).map((n) => (
                                        <tr role="row" key={n.id}>
                                            <td role="cell">
                                                <strong>{n.name}</strong>
                                                <small>ID {n.id}</small>
                                            </td>
                                            <td role="cell"><span className="mobile-cell-label" aria-hidden="true">协议</span>{n.type || "—"}</td>
                                            <td role="cell"><span className="mobile-cell-label" aria-hidden="true">最近心跳</span>{date(n.last_seen_at)}</td>
                                            <td role="cell"><span className="mobile-cell-label" aria-hidden="true">应用状态</span>
                                                {n.sync_status || "未确认"}
                                                {n.error_code && (
                                                    <small>
                                                        {n.error_code}
                                                    </small>
                                                )}
                                            </td>
                                            <td role="cell"><span className="mobile-cell-label" aria-hidden="true">操作</span>
                                                <div className="inline-actions">
                                                    <button onClick={() => setNodeDetailsId(n.id)}>详情</button>
                                                    {fullAccess && <><button
                                                        onClick={() => {
                                                            const key =
                                                                Array.from(
                                                                    crypto.getRandomValues(
                                                                        new Uint8Array(
                                                                            32,
                                                                        ),
                                                                    ),
                                                                    (n) =>
                                                                        n
                                                                            .toString(
                                                                                16,
                                                                            )
                                                                            .padStart(
                                                                                2,
                                                                                "0",
                                                                            ),
                                                                ).join("");
                                                            if (
                                                                !window.confirm(
                                                                    `为节点 ${n.name} 配置新签名密钥？旧密钥将失效。`,
                                                                )
                                                            )
                                                                return;
                                                            void run(
                                                                async () => {
                                                                    const path = prefix + "/server/vasmax/credentials/" + n.id;
                                                                    const pending = { path, name: n.name, key, id: null };
                                                                    setNodeKey(pending);
                                                                    const result = await send(path, { key });
                                                                    setNodeKey({ ...pending, id: result.key_id });
                                                                },
                                                                "节点密钥已配置。",
                                                            );
                                                        }}
                                                    >
                                                        生成密钥
                                                    </button>
                                                    <button
                                                        onClick={() =>
                                                            void action(
                                                                `${prefix}/server/vasmax/credentials/${n.id}`,
                                                                {},
                                                                "撤销该节点密钥？节点签名请求将被拒绝。",
                                                                "节点密钥已撤销。",
                                                                "DELETE",
                                                            )
                                                        }
                                                    >
                                                        撤销密钥
                                                    </button></>}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table></ResponsiveTable>
                            {!visibleNodes.length && !busy && <p className="empty">没有匹配的节点</p>}
                        </div>
                        <div className="toolbar">
                            <Button variant="outline" disabled={currentNodePage <= 1} onClick={() => setNodePage(currentNodePage - 1)}>上一页</Button>
                            <span>第 {currentNodePage} 页</span>
                            <Button variant="outline" disabled={currentNodePage * 20 >= visibleNodes.length} onClick={() => setNodePage(currentNodePage + 1)}>下一页</Button>
                        </div>
                    </section>
                )}
                {section === "audit" && <nav className="audit-jump" aria-label="审计页面快捷入口">
                    <a href="#audit-domain-usage">域名流量</a>
                    <a href="#audit-access-events">访问记录</a>
                </nav>}
                {section === "audit" && (
                    <section className="panel" id="audit-domain-usage">
                        <h2>域名流量统计</h2>
                        <p>
                            显示节点实际记录的上下载字节，时间边界为
                            UTC。未知目标的字节单独列出。
                        </p>
                        <div className="toolbar wrap audit-filters domain-filters">
                            <label>
                                统计周期
                                <select
                                    value={flowDomainPeriod}
                                    onChange={(e) => setFlowDomainPeriod(e.target.value)}
                                >
                                    <option value="daily">今日</option>
                                    <option value="monthly">本月</option>
                                    <option value="total">累计</option>
                                </select>
                            </label>
                            <label>
                                用户 ID（可选）
                                <input
                                    type="number"
                                    min="1"
                                    value={auditUser}
                                    onChange={(e) =>
                                        setAuditUser(e.target.value)
                                    }
                                />
                            </label>
                            <label>
                                节点 ID（可选）
                                <input
                                    type="number"
                                    min="1"
                                    value={auditServer}
                                    onChange={(e) =>
                                        setAuditServer(e.target.value)
                                    }
                                />
                            </label>
                            <label className="audit-domain-filter">
                                设备 ID（可选）
                                <input
                                    value={flowDomainDevice}
                                    onChange={(e) =>
                                        setFlowDomainDevice(e.target.value)
                                    }
                                />
                            </label>
                            <label>
                                核心
                                <select
                                    value={flowDomainCore}
                                    onChange={(e) =>
                                        setFlowDomainCore(e.target.value)
                                    }
                                >
                                    <option value="">全部</option>
                                    <option value="xray">Xray</option>
                                    <option value="sing-box">sing-box</option>
                                </select>
                            </label>
                            <Button disabled={flowDomainLoading} onClick={() => void fetchDomainPage(1, true)}>
                                {flowDomainLoading ? "查询中…" : "查询统计"}
                            </Button>
                            {fullAccess && <Button variant="outline" disabled={!domainMatches || !flowDomainData || busy || flowDomainLoading}
                                onClick={() => {
                                    if (!flowDomainQuery || !domainMatches) return;
                                    const params = new URLSearchParams(flowDomainQuery);
                                    params.delete("page");
                                    params.delete("per_page");
                                    void run(() => downloadCsv(prefix + "/vasmax/flows/domains/export?" + params, "vasmax-domain-traffic.csv"));
                                }}>导出流量 CSV</Button>}
                        </div>
                        {!domainMatches && <p className="subtle">先查询所选范围，再翻页{fullAccess ? "或导出" : ""}。</p>}
                        {flowDomainData && (
                            <>
                                <p>
                                    UTC 日期范围 {flowDomainData.period_from} 至 {flowDomainData.period_to}，最早保留日期 {flowDomainData.retained_from}。
                                    分页和导出会读取最新汇总，结果可能随新入账流量变化。只有能够归属到连接的域名才单列。
                                    {flowDomainQuery?.get("core") !== "sing-box" && " Xray 上、下行可能含管道计量。端点写入是其中已确认的子集。"}
                                    {flowDomainData.measurement_status ===
                                        "unavailable" &&
                                        " 当前范围没有计量样本。"}
                                </p>
                                <div><ResponsiveTable label="域名流量统计">
                                    <table className="audit-rows">
                                        <thead>
                                            <tr>
                                                <th>域名</th>
                                                <th>上传字节</th>
                                                <th>下载字节</th>
                                                {flowDomainQuery?.get("core") !== "sing-box" && <th>Xray 端点写入（上 / 下行）</th>}
                                                <th>未确认上传 / 下载</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {flowDomainData.rows.map(
                                                (row: RecordValue) => (
                                                    <tr key={row.domain}>
                                                        <td>{row.domain}</td>
                                                        <td>
                                                            {row.upload_bytes ??
                                                                "—"}
                                                        </td>
                                                        <td>
                                                            {row.download_bytes ??
                                                                "—"}
                                                        </td>
                                                        {flowDomainQuery?.get("core") !== "sing-box" && <td>{Number(row.xray_endpoint_upload_bytes) > 0 ? row.xray_endpoint_upload_bytes : "—"} / {Number(row.xray_endpoint_download_bytes) > 0 ? row.xray_endpoint_download_bytes : "—"}</td>}
                                                        <td>
                                                            {row.uncertain_upload_bytes ??
                                                                "—"}{" "}
                                                            /{" "}
                                                            {row.uncertain_download_bytes ??
                                                                "—"}
                                                        </td>
                                                    </tr>
                                                ),
                                            )}
                                            <tr>
                                                <td>未知目标</td>
                                                <td>
                                                    {flowDomainData.unknown
                                                        ?.upload_bytes ?? "—"}
                                                </td>
                                                <td>
                                                    {flowDomainData.unknown
                                                        ?.download_bytes ?? "—"}
                                                </td>
                                                {flowDomainQuery?.get("core") !== "sing-box" && <td>{Number(flowDomainData.unknown?.xray_endpoint_upload_bytes) > 0 ? flowDomainData.unknown?.xray_endpoint_upload_bytes : "—"} / {Number(flowDomainData.unknown?.xray_endpoint_download_bytes) > 0 ? flowDomainData.unknown?.xray_endpoint_download_bytes : "—"}</td>}
                                                <td>
                                                    {flowDomainData.unknown
                                                        ?.uncertain_upload_bytes ??
                                                        "—"}{" "}
                                                    /{" "}
                                                    {flowDomainData.unknown
                                                        ?.uncertain_download_bytes ??
                                                        "—"}
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table></ResponsiveTable>
                                </div>
                                <div className="pagination">
                                    <Button
                                        variant="outline"
                                        disabled={!domainMatches || flowDomainLoading || flowDomainPage <= 1}
                                        onClick={() => void fetchDomainPage(flowDomainPage - 1)}
                                    >
                                        上一页
                                    </Button>
                                    <span>第 {flowDomainPage} 页</span>
                                    <Button
                                        variant="outline"
                                        disabled={!domainMatches || flowDomainLoading || !flowDomainData.has_more}
                                        onClick={() => void fetchDomainPage(flowDomainPage + 1)}
                                    >
                                        下一页
                                    </Button>
                                </div>
                            </>
                        )}
                    </section>
                )}
                {section === "audit" && (
                    <section className="panel" id="audit-access-events">
                        <h2>访问记录</h2>
                        <p>
                            查询单个节点最近 24 小时的访问记录。访问事件不含字节计量，未知字段显示为 —。
                        </p>
                        <div className="toolbar wrap audit-filters">
                            <label>
                                节点 ID
                                <input
                                    type="number" inputMode="numeric"
                                    min="1"
                                    value={auditServer}
                                    onChange={(e) =>
                                        setAuditServer(e.target.value)
                                    }
                                />
                            </label>
                            <label>
                                用户 ID
                                <input
                                    type="number" inputMode="numeric"
                                    min="1"
                                    value={auditUser}
                                    onChange={(e) =>
                                        setAuditUser(e.target.value)
                                    }
                                />
                            </label>
                            <label className="audit-domain-filter">
                                域名
                                <input inputMode="url" autoCapitalize="none" spellCheck={false}
                                    value={auditDomain}
                                    onChange={(e) =>
                                        setAuditDomain(e.target.value)
                                    }
                                />
                            </label>
                            <Button disabled={!auditServer || busy} onClick={() => void fetchAuditPage(1)}>
                                查询
                            </Button>
                            {fullAccess && (
                            <Button variant="outline" disabled={!currentAudit || busy}
                                onClick={() => {
                                    if (!currentAudit) return;
                                    const params = new URLSearchParams(currentAudit.filters);
                                    params.set("from", String(currentAudit.window.from));
                                    params.set("to", String(currentAudit.window.to));
                                    void run(() => downloadCsv(prefix + "/server/vasmax/audit/export?" + params, "vasmax-access-events.csv"));
                                }}>导出 CSV</Button>
                            )}
                        </div>
                        <div><ResponsiveTable label="访问审计结果">
                            <table className="audit-rows" aria-label="访问记录">
                                <thead>
                                    <tr>
                                        <th scope="col">域名 / 地址</th>
                                        <th scope="col">时间</th>
                                        <th scope="col">用户 ID</th>
                                        <th scope="col">设备</th>
                                        <th scope="col">归属</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {currentAudit?.data.map((e) => (
                                        <tr key={e.event_id}>
                                            <td>{e.domain || e.target_ip || "—"}</td>
                                            <td>{date(e.recorded_at)}</td>
                                            <td>{e.user_id}</td>
                                            <td>{e.device_id || "—"}</td>
                                            <td>
                                                {({
                                                    device_node_reported: "节点报告 · 设备",
                                                    user_node_reported: "节点报告 · 用户",
                                                    device_unverified: "设备未核验",
                                                } as Record<string, string>)[e.attribution_status] || e.attribution_status || "未知"}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table></ResponsiveTable>
                            {currentAudit && currentAudit.data.length === 0 && (
                                <p className="empty">所选时段没有匹配记录。</p>
                            )}
                        </div>
                        {currentAudit && (
                            <div className="toolbar wrap">
                                <span>{date(currentAudit.window.from)} 至 {date(currentAudit.window.to)} · 第 {currentAudit.pagination.page} 页</span>
                                <Button variant="outline" disabled={busy || currentAudit.pagination.page === 1}
                                    onClick={() => void fetchAuditPage(currentAudit.pagination.page - 1, true)}>上一页</Button>
                                <Button variant="outline" disabled={busy || !currentAudit.pagination.has_more || currentAudit.pagination.page >= 1000}
                                    onClick={() => void fetchAuditPage(currentAudit.pagination.page + 1, true)}>下一页</Button>
                            </div>
                        )}
                    </section>
                )}
                {section === "security" && <AdminSecurityCard />}
                {directorySection && (
                    <section className="panel">
                        <div className="panel-head">
                            <div>
                                <h2>
                                    {section === "devices"
                                        ? "已登记的设备"
                                        : "账号安全事件"}
                                </h2>
                                <p>
                                    {section === "devices"
                                        ? "从所属账号查看节点回执并管理设备。"
                                        : "记录登录、密码变更与账号状态操作。"}
                                </p>
                            </div>
                            <label>
                                按用户 ID 筛选
                                <input
                                    type="number"
                                    min="1"
                                    value={directoryUser}
                                    onChange={(e) => {
                                        setDirectoryPage(1);
                                        setDirectoryUser(e.target.value);
                                    }}
                                />
                            </label>
                        </div>
                        <div><ResponsiveTable label={section === "devices" ? "设备目录" : "账号安全事件"}>
                            <table>
                                <thead>
                                    {section === "devices" ? (
                                        <tr>
                                            <th>设备</th>
                                            <th>所属账号</th>
                                            <th>状态</th>
                                            <th>登记时间</th>
                                            <th>操作</th>
                                        </tr>
                                    ) : (
                                        <tr>
                                            <th>时间</th>
                                            <th>用户</th>
                                            <th>操作者</th>
                                            <th>事件</th>
                                        </tr>
                                    )}
                                </thead>
                                <tbody>
                                    {(directory?.items ?? []).map(
                                        (item: RecordValue) =>
                                            section === "devices" ? (
                                                <tr key={item.id}>
                                                    <td>
                                                        {item.name}
                                                        <small>
                                                            {item.type}
                                                        </small>
                                                    </td>
                                                    <td>
                                                        {item.username ||
                                                            item.user_id}
                                                    </td>
                                                    <td>
                                                        {item.revoked_at
                                                            ? "已停用"
                                                            : "已启用"}
                                                    </td>
                                                    <td>
                                                        {date(item.created_at)}
                                                    </td>
                                                    <td>
                                                        <button
                                                            onClick={() => {
                                                                changeSection(
                                                                    "users",
                                                                );
                                                                openDetail(item.user_id);
                                                            }}
                                                        >
                                                            查看与管理
                                                        </button>
                                                    </td>
                                                </tr>
                                            ) : (
                                                <tr key={item.id}>
                                                    <td>
                                                        {date(item.created_at)}
                                                    </td>
                                                    <td>{item.user_id}</td>
                                                    <td>
                                                        {item.actor_id ?? "—"}
                                                    </td>
                                                    <td>{item.action}</td>
                                                </tr>
                                            ),
                                    )}
                                </tbody>
                            </table></ResponsiveTable>
                        </div>
                        {directoryRead.pending && <p role="status">正在读取记录…</p>}
                        {directoryRead.error && <p className="alert error" role="alert">
                            {directoryRead.error} <Button variant="outline" onClick={directoryRead.retry}>重试读取</Button>
                        </p>}
                        {directory && !directory.items.length && (
                            <p className="empty">当前没有记录。</p>
                        )}
                        {directory && (
                            <div className="toolbar">
                                <Button
                                    variant="outline"
                                    disabled={directory.page <= 1}
                                    onClick={() =>
                                        setDirectoryPage((n) => n - 1)
                                    }
                                >
                                    上一页
                                </Button>
                                <span>
                                    第 {directory.page} 页 · 共{" "}
                                    {directory.total} 条
                                </span>
                                <Button
                                    variant="outline"
                                    disabled={
                                        directory.page * directory.per_page >=
                                        directory.total
                                    }
                                    onClick={() =>
                                        setDirectoryPage((n) => n + 1)
                                    }
                                >
                                    下一页
                                </Button>
                            </div>
                        )}
                    </section>
                )}
                {section === "operations" && (
                    <section className="panel">
                        <h2>操作日志</h2>
                        <form className="toolbar wrap" onSubmit={(event) => {
                            event.preventDefault();
                            const form = new FormData(event.currentTarget);
                            setLogFilter({ q: String(form.get("q") || ""), method: String(form.get("method") || ""), direction: String(form.get("direction") || "desc") });
                            setLogPage(1);
                            operationsRead.retry();
                        }}>
                            <label>搜索操作 <input name="q" maxLength={100} defaultValue={logFilter.q} /></label>
                            <label>方法 <select name="method" defaultValue={logFilter.method}>
                                <option value="">全部</option><option>POST</option><option>PUT</option><option>PATCH</option><option>DELETE</option>
                            </select></label>
                            <label>时间顺序 <select name="direction" defaultValue={logFilter.direction}>
                                <option value="desc">最新优先</option><option value="asc">最早优先</option>
                            </select></label>
                            <Button type="submit" disabled={busy}>查询</Button>
                        </form>
                        {operationsRead.pending && <p role="status">正在读取操作日志…</p>}
                        {operationsRead.error && <p className="alert error" role="alert">
                            {operationsRead.error} <Button variant="outline" onClick={operationsRead.retry}>重试读取</Button>
                        </p>}
                        <div><ResponsiveTable label="后台操作日志">
                            <table>
                                <thead>
                                    <tr>
                                        <th>时间</th>
                                        <th>管理员</th>
                                        <th>操作</th>
                                        <th>方法</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {operations?.items?.map((o: RecordValue) => (
                                        <tr key={o.id}>
                                            <td>{date(o.created_at)}</td>
                                            <td>{o.admin_id}</td>
                                            <td>{o.action}</td>
                                            <td>{o.method}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table></ResponsiveTable>
                            {operations?.items?.length === 0 && !busy && (
                                <p className="empty">没有匹配的操作记录</p>
                            )}
                        </div>
                        {operations && <div className="toolbar">
                            <Button variant="outline" disabled={busy || logPage <= 1} onClick={() => setLogPage(logPage - 1)}>上一页</Button>
                            <span>第 {logPage} 页 · 共 {operations.total} 条</span>
                            <Button variant="outline" disabled={busy || logPage * operations.per_page >= operations.total} onClick={() => setLogPage(logPage + 1)}>下一页</Button>
                        </div>}
                    </section>
                )}
                {section === "settings" && settings && (
                    <form className="panel narrow" onSubmit={(event) => {
                        event.preventDefault();
                        const values = new FormData(event.currentTarget);
                        void action(
                            prefix + "/vasmax/settings",
                            {
                                audit_retention_days: Number(values.get("audit_retention_days")),
                                aggregate_retention_days: Number(values.get("aggregate_retention_days")),
                            },
                            "确认修改审计保留期？",
                            "审计设置已保存。",
                            "PUT",
                        );
                    }}>
                        <h2>审计保留期</h2>
                        <label>原始事件保留天数
                            <input type="number" name="audit_retention_days" required min="1" max="365"
                                defaultValue={settings.audit_retention_days} />
                        </label>
                        <label>聚合记录保留天数
                            <input type="number" name="aggregate_retention_days" required min="60" max="3650"
                                defaultValue={settings.aggregate_retention_days} />
                        </label>
                        <Button type="submit" disabled={busy}>保存设置</Button>
                    </form>
                )}
                {accountAction && <AccountDialog action={accountAction} request={adminRequest} busy={busy} error={error}
                    onClose={() => openAccount(null)} onSave={(data) => void saveAccount(accountAction, data)} />}
                {devicePolicy && (
                    <ModalFrame label="设备限速" busy={busy} onClose={() => setDevicePolicy(null)}>
                        <form
                            className="modal narrow"
                            onSubmit={(event) => {
                                event.preventDefault();
                                void run(async () => {
                                    const payload: RecordValue = {};
                                    for (const key of [
                                        "upload_mbps",
                                        "download_mbps",
                                        "total_mbps",
                                    ])
                                        payload[key] =
                                            devicePolicy[key] === "" ||
                                            devicePolicy[key] == null
                                                ? null
                                                : Number(devicePolicy[key]);
                                    await send(
                                        `${prefix}/vasmax/devices/${devicePolicy.device_id}/flow-policy`,
                                        payload,
                                        "PATCH",
                                    );
                                    setDevicePolicy(null);
                                    setMessage("设备策略已保存，执行情况以节点回执为准。");
                                    if (detail) loadDetail(detail.id);
                                });
                            }}
                        >
                            <h2>设备限速</h2>
                            {error && <p className="alert error" role="alert">{error}</p>}
                            <p className="notice">
                                单位为 Mbps。留空或 0
                                表示不追加设备限制，账号限制仍然适用。执行结果以节点实际回执为准。
                            </p>
                            {[
                                ["upload_mbps", "上传"],
                                ["download_mbps", "下载"],
                                ["total_mbps", "总速率"],
                            ].map(([field, label]) => (
                                <label key={field}>
                                    {label}
                                    <input
                                        type="number"
                                        min="0"
                                        max="100000"
                                        step="1"
                                        value={devicePolicy[field] ?? ""}
                                        onChange={(event) =>
                                            setDevicePolicy({
                                                ...devicePolicy,
                                                [field]: event.target.value,
                                            })
                                        }
                                    />
                                </label>
                            ))}
                            <div className="modal-actions">
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => setDevicePolicy(null)}
                                >
                                    取消
                                </Button>
                                <Button type="submit" disabled={busy}>
                                    保存
                                </Button>
                            </div>
                        </form>
                    </ModalFrame>
                )}
                {nodeKey && (
                    <ModalFrame label="节点签名密钥" busy={busy} onClose={() => {
                        if (nodeKey.id || window.confirm("尚未核对密钥。关闭将丢失本次密钥，确定关闭？")) setNodeKey(null);
                    }}>
                        <div className="modal narrow">
                            <h2>{nodeKey.name} · 节点签名密钥</h2>
                            {error && <p className="alert error" role="alert">{error}</p>}
                            {message && <p className="alert success" role="status">{message}</p>}
                            {nodeKey.id ? <>
                                <p className="notice">请立即妥善保存并配置到节点，关闭后无法再次查看。</p>
                                <label>密钥 ID<input readOnly value={nodeKey.id} /></label>
                            </> : <>
                                <p role="status">签发结果尚未确认。请保持页面打开，核对通过后再配置节点。</p>
                                <Button disabled={busy} onClick={() => void run(async () => {
                                    const result = await send(nodeKey.path + "/verify", { key: nodeKey.key });
                                    setNodeKey({ ...nodeKey, id: result.key_id });
                                }, "已核对当前有效密钥。")}>核对密钥</Button>
                            </>}
                            <label>
                                密钥
                                <input readOnly value={nodeKey.key} />
                            </label>
                            <div className="modal-actions">
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        void navigator.clipboard
                                            .writeText(nodeKey.key)
                                            .then(() =>
                                                setMessage("节点密钥已复制。"),
                                            )
                                            .catch(() =>
                                                setError(
                                                    "复制失败，请手动复制。",
                                                ),
                                            )
                                    }
                                >
                                    复制密钥
                                </Button>
                                <Button disabled={busy || !nodeKey.id} onClick={() => setNodeKey(null)}>
                                    已保存
                                </Button>
                            </div>
                        </div>
                    </ModalFrame>
                )}
            </main>
        </div>
    );
}

const element = document.getElementById("root");
if (element)
    createRoot(element).render(
        <React.StrictMode>
            <App />
        </React.StrictMode>,
    );
