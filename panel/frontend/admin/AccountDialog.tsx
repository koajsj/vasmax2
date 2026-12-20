import React, { useState } from "react";
import { Button } from "./components/ui/button";
import { ModalFrame } from "./settings/controls";
import { useScopedRead } from "./useScopedRead";

type RecordValue = Record<string, any>;
type Options = {
    plans: { id: number; name: string }[];
    protocols: string[];
    nodes: { id: number; name: string; type: string }[];
};
export type AccountAction =
    | { kind: "create"; planId?: number }
    | { kind: "edit"; user: RecordValue }
    | { kind: "reset"; id: number };

const userNumberFields = [
    "plan_id", "expired_at", "transfer_enable", "daily_quota_bytes", "monthly_quota_bytes",
    "upload_mbps", "download_mbps", "speed_limit", "device_limit", "connection_limit",
] as const;

function userFormPayload(form: RecordValue): RecordValue {
    const data: RecordValue = {
        username: form.username || null,
        email: form.email || null,
        remarks: form.remarks || null,
        allowed_protocols: form.allowed_protocols ?? null,
        allowed_node_ids: form.allowed_node_ids ?? null,
    };
    for (const field of userNumberFields) {
        const value = form[field];
        data[field] = value === "" || value == null ? null : Number(value);
    }
    return data;
}

const quotaFields = new Set(["transfer_enable", "daily_quota_bytes", "monthly_quota_bytes"]);
const bytesPerGB = 1_000_000_000n;
const maxUserQuota = 9_007_199_254_740_991n;

function quotaGB(value: unknown): string {
    if (value === "" || value == null || !/^\d+$/.test(String(value))) return "";
    const bytes = BigInt(String(value));
    const fraction = String(bytes % bytesPerGB).padStart(9, "0").replace(/0+$/, "");
    return `${bytes / bytesPerGB}${fraction ? `.${fraction}` : ""}`;
}

function quotaBytes(value: string): string | null {
    if (!value) return "";
    if (!/^\d{1,7}(?:\.\d{1,9})?$/.test(value)) return null;
    const [whole, fraction = ""] = value.split(".");
    const bytes = BigInt(whole) * bytesPerGB + BigInt(fraction.padEnd(9, "0"));
    return bytes <= maxUserQuota ? bytes.toString() : null;
}

const randomPassword = () => {
    const groups = [
        "ABCDEFGHJKLMNPQRSTUVWXYZ",
        "abcdefghijkmnopqrstuvwxyz",
        "23456789",
        "!@#$%&*+-_",
    ];
    const all = groups.join("");
    const sample = (alphabet: string) => {
        const limit = Math.floor(256 / alphabet.length) * alphabet.length;
        const buffer = new Uint8Array(1);
        do {
            crypto.getRandomValues(buffer);
        } while (buffer[0] >= limit);
        return alphabet[buffer[0] % alphabet.length];
    };
    return (
        groups.map(sample).join("") +
        Array.from({ length: 20 }, () => sample(all)).join("")
    );
};

function PasswordFields({ label, busy }: { label: string; busy: boolean }) {
    const [password, onPassword] = useState("");
    const [confirmation, onConfirmation] = useState("");
    const hintId = React.useId();
    const [visible, setVisible] = useState(false);
    const [feedback, setFeedback] = useState("");

    async function copy() {
        try {
            await navigator.clipboard.writeText(password);
            setFeedback("密码已复制，请妥善保存。");
        } catch {
            setVisible(true);
            setFeedback("无法访问剪贴板，请手动复制密码。");
        }
    }

    return <fieldset className="password-fields" disabled={busy}>
        <legend>登录密码</legend>
        <p id={hintId} className="subtle">12–128 个字符，包含大写字母、小写字母、数字和符号。</p>
        <label>{label}
            <input type={visible ? "text" : "password"} autoComplete="new-password" minLength={12} maxLength={128}
                required aria-describedby={hintId} name="password" value={password} onChange={(event) => {
                    setFeedback("");
                    onPassword(event.target.value);
                }} />
        </label>
        <label>确认{label}
            <input type="password" autoComplete="new-password" minLength={12} maxLength={128}
                required name="password_confirmation" value={confirmation} onChange={(event) => onConfirmation(event.target.value)} />
        </label>
        <div className="inline-actions">
            <Button type="button" variant="outline" aria-pressed={visible} onClick={() => setVisible(!visible)}>显示密码</Button>
            <Button type="button" variant="outline" onClick={() => {
                const value = randomPassword();
                onPassword(value);
                onConfirmation(value);
                setFeedback("已生成强密码。");
            }}>生成强密码</Button>
            <Button type="button" variant="outline" disabled={!password} onClick={() => void copy()}>复制密码</Button>
        </div>
        <p className="subtle" role="status">{feedback}</p>
        <label className="check"><input type="checkbox" name="force_change" defaultChecked />首次登录必须修改密码</label>
    </fieldset>;
}

const titles = { create: "添加用户", edit: "编辑用户", reset: "重置登录密码" };
const fields = [
    ["username", "用户名", "text"], ["email", "邮箱（可选）", "email"],
    ["expired_at", "有效期（Unix 秒）", "number"], ["transfer_enable", "总流量配额（GB）", "number"],
    ["daily_quota_bytes", "每日配额（GB）", "number"], ["monthly_quota_bytes", "每月配额（GB）", "number"],
    ["upload_mbps", "上传限速（Mbps）", "number"], ["download_mbps", "下载限速（Mbps）", "number"],
    ["speed_limit", "总速率限制（Mbps）", "number"], ["device_limit", "设备数量限制", "number"],
    ["connection_limit", "连接数量限制", "number"], ["remarks", "备注", "text"],
];

export function AccountDialog({ action, request, busy, error, onClose, onSave }: {
    action: AccountAction;
    request: (path: string, init: RequestInit) => Promise<Options>;
    busy: boolean;
    error: string;
    onClose: () => void;
    onSave: (data: RecordValue) => void;
}) {
    const reset = action.kind === "reset";
    const create = action.kind === "create";
    const options = useScopedRead<Options>(reset ? null : "vasmax/options", request);
    const [form, setForm] = useState<RecordValue>(() => action.kind === "edit" ? action.user : {
        plan_id: action.kind === "create" ? action.planId ?? "" : "", state: "active",
    });
    const [validation, setValidation] = useState("");
    const change = (key: string, value: unknown) => setForm({ ...form, [key]: value });
    const ready = reset || !!options.data;

    function submit(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (busy || !ready) return;
        const data: RecordValue = reset ? { id: action.id } : userFormPayload(form);
        if (action.kind === "edit") {
            const original = userFormPayload(action.user);
            for (const field of Object.keys(data)) {
                if (JSON.stringify(data[field]) === JSON.stringify(original[field])) delete data[field];
            }
            if (!Object.keys(data).length) return setValidation("没有待保存的修改。");
        } else {
            const values = new FormData(event.currentTarget);
            data.password = values.get("password");
            data.password_confirmation = values.get("password_confirmation");
            data.force_password_change = values.has("force_change");
            if (data.password !== data.password_confirmation) return setValidation("两次密码不一致。");
            if (reset && !window.confirm("重置该用户的登录密码并撤销旧会话？")) return;
            if (create) {
                data.state = form.state;
                for (const field of userNumberFields) {
                    if (field !== "plan_id" && data[field] === null) delete data[field];
                }
            }
        }
        setValidation("");
        onSave(data);
    }

    function selection(key: "allowed_protocols" | "allowed_node_ids", label: string, choices: React.ReactNode) {
        const custom = form[key] != null;
        return <div>
            <label>{label}权限
                <select value={custom ? "custom" : "inherit"}
                    onChange={(e) => change(key, e.target.value === "inherit" ? null : [])}>
                    <option value="inherit">继承访问策略</option>
                    <option value="custom">指定{label}</option>
                </select>
            </label>
            {custom && <label>可用{label}（多选，空选即不允许）
                <select multiple value={form[key].map(String)} onChange={(e) =>
                    change(key, Array.from(e.target.selectedOptions, (item) =>
                        key === "allowed_node_ids" ? Number(item.value) : item.value))}>
                    {choices}
                </select>
            </label>}
        </div>;
    }

    const title = titles[action.kind];
    return <ModalFrame label={title} busy={busy} onClose={onClose}>
        <form className={reset ? "modal narrow" : "modal account-form"} onSubmit={submit}>
            <div className="panel-head">
                <h2>{title}</h2>
                <button type="button" className="close" aria-label="关闭" disabled={busy} onClick={onClose}>×</button>
            </div>
            {(validation || error) && <p className="alert error" role="alert">{validation || error}</p>}
            {options.pending && <p role="status">正在读取访问策略和节点…</p>}
            {options.error && <div role="alert" className="alert error">
                读取策略失败。{options.error} <Button type="button" variant="outline" onClick={options.retry}>重试</Button>
            </div>}
            {options.data && <fieldset disabled={busy} className="form-fields form-grid">
                {fields.map(([key, label, type]) => <label key={key}>{label}
                    {quotaFields.has(key) ? <input type="text" inputMode="decimal" maxLength={17}
                        required={key === "transfer_enable" && !create} defaultValue={quotaGB(form[key])}
                        onChange={(e) => {
                            const value = quotaBytes(e.target.value.trim());
                            e.target.setCustomValidity(value === null ? "请输入有效的 GB 数值（最多 9 位小数）。" : "");
                            if (value !== null) change(key, value);
                        }} /> : <input type={type} min={type === "number" ? 0 : undefined}
                        required={key === "username" && (create || !form.email)}
                        value={form[key] ?? ""} onChange={(e) => change(key, e.target.value)} />}
                </label>)}
                <label>访问策略
                    <select value={form.plan_id ?? ""} onChange={(e) => change("plan_id", e.target.value)}>
                        <option value="">不分配</option>
                        {form.plan_id && !options.data.plans.some((p) => p.id === Number(form.plan_id)) &&
                            <option disabled value={form.plan_id}>原策略不可用（#{form.plan_id}）</option>}
                        {options.data.plans.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select>
                </label>
                {create && <label>初始状态
                    <select value={form.state} onChange={(e) => change("state", e.target.value)}>
                        <option value="active">正常</option><option value="suspended">停用</option><option value="banned">封禁</option>
                    </select>
                </label>}
                {selection("allowed_protocols", "协议", options.data.protocols.map((item) =>
                    <option key={item} value={item}>{item}</option>))}
                {selection("allowed_node_ids", "节点", options.data.nodes.map((node) =>
                    <option key={node.id} value={node.id}>{node.name} · {node.type}</option>))}
            </fieldset>}
            {options.data && <p className="notice">{create
                ? "分配策略后，留空的总配额、总速率、设备上限、连接上限和有效期使用策略默认值。"
                : "有效期留空为不限。改派策略时，未修改的配额和基础限制使用新策略默认值。节点应用状态以回执为准。"}</p>}
            {ready && (reset || create) && <PasswordFields label={reset ? "新密码" : "初始密码"} busy={busy} />}
            <div className="modal-actions">
                <Button type="button" variant="outline" disabled={busy} onClick={onClose}>取消</Button>
                <Button type="submit" disabled={busy || !ready}>{busy ? "正在提交…" : reset ? "重置密码" : "保存"}</Button>
            </div>
        </form>
    </ModalFrame>;
}
