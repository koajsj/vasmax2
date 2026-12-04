import { useEffect, useRef, useState, type PropsWithChildren, type ReactNode } from "react";
import { Button } from "../components/ui/button";
import type { AdminRequest } from "../AdminRoles";

export type Props = { request: AdminRequest };
export type Page<T> = { items: T[]; page: number; per_page: number; total: number };
export type Choice = { value: string; label: string };
export type Value = string | number | boolean | null | object;
export type ConfigField = {
    type: string;
    label?: string;
    placeholder?: string;
    description?: string;
    value?: Value;
    options?: unknown;
    sensitive?: boolean;
    configured?: boolean;
    required?: boolean;
};

export const timestamp = (seconds: number | null) =>
    seconds ? new Date(seconds * 1000).toLocaleString("zh-CN") : "—";

const errorText = (error: unknown) =>
    error instanceof Error && error.message ? error.message : "请求失败，请重试。";

export function useResource<T>(request: AdminRequest, path: string | null, postBody?: string) {
    const [revision, setRevision] = useState(0);
    const key = path === null ? null : JSON.stringify([path, postBody, revision]);
    const [result, setResult] = useState<{ key: string; data?: T; error?: string } | null>(null);

    useEffect(() => {
        if (key === null || path === null) return;
        const controller = new AbortController();
        setResult(null);
        const init: RequestInit = { signal: controller.signal };
        if (postBody !== undefined) {
            init.method = "POST";
            init.body = postBody;
        }
        void request(path, init)
            .then((data: T) => {
                if (!controller.signal.aborted) setResult({ key, data });
            })
            .catch((error: unknown) => {
                if (!controller.signal.aborted) setResult({ key, error: errorText(error) });
            });
        return () => controller.abort();
    }, [request, path, postBody, key, revision]);

    const active = result?.key === key ? result : null;
    return {
        data: active?.data,
        error: active?.error,
        loading: key !== null && active === null,
        refresh: () => setRevision((value) => value + 1),
    };
}

export const post = (request: AdminRequest, path: string, body: object) =>
    request(path, { method: "POST", body: JSON.stringify(body) });

export function useOperation() {
    const active = useRef(false);
    const [pending, setPending] = useState(false);
    const [error, setError] = useState("");
    const [message, setMessage] = useState("");

    async function run(action: () => Promise<void>, feedback: string) {
        if (active.current) return;
        active.current = true;
        setPending(true);
        setError("");
        setMessage("");
        try {
            await action();
            setMessage(feedback);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setPending(false);
            active.current = false;
        }
    }

    function announce(text: string) {
        setError("");
        setMessage(text);
    }

    function reject(text: string) {
        setMessage("");
        setError(text);
    }

    return { pending, error, message, run, announce, reject };
}

export function Feedback({ error, message }: { error?: string; message?: string }) {
    return (
        <>
            {error && (
                <p role="alert" className="alert error">
                    {error}
                </p>
            )}
            {message && (
                <p role="status" className="alert success">
                    {message}
                </p>
            )}
        </>
    );
}

export function Result({
    loading,
    error,
    retry,
    empty,
    children,
}: {
    loading: boolean;
    error?: string;
    retry: () => void;
    empty?: string;
    children: ReactNode;
}) {
    if (error)
        return (
            <>
                <Feedback error={error} />
                <Button type="button" variant="outline" onClick={retry}>
                    重试
                </Button>
            </>
        );
    if (loading) return <p role="status">正在加载…</p>;
    if (empty) return <p className="empty">{empty}</p>;
    return <>{children}</>;
}

export function Pagination({
    page,
    last,
    change,
}: {
    page: number;
    last: number;
    change: (page: number) => void;
}) {
    return (
        <div className="pagination" aria-label="分页">
            <Button type="button" variant="outline" disabled={page <= 1} onClick={() => change(page - 1)}>
                上一页
            </Button>
            <span>
                第 {page} / {last} 页
            </span>
            <Button type="button" variant="outline" disabled={page >= last} onClick={() => change(page + 1)}>
                下一页
            </Button>
        </div>
    );
}

function optionsOf(options: unknown): Choice[] {
    if (!options || typeof options !== "object") return [];
    return Object.entries(options).flatMap(([id, option]: [string, unknown]) => {
        if (typeof option === "string" || typeof option === "number") {
            return [{ value: Array.isArray(options) ? String(option) : id, label: String(option) }];
        }
        if (
            option &&
            typeof option === "object" &&
            "value" in option &&
            (typeof option.value === "string" || typeof option.value === "number")
        ) {
            const label =
                "label" in option && typeof option.label === "string" ? option.label : String(option.value);
            return [{ value: String(option.value), label }];
        }
        return [];
    });
}

export const booleanType = (type: string) => ["boolean", "bool", "switch", "checkbox"].includes(type);
export const numberType = (type: string) => ["number", "integer", "float"].includes(type);

export function textValue(value: Value | undefined) {
    if (value === null || value === undefined) return "";
    return typeof value === "object" ? JSON.stringify(value, null, 2) : String(value);
}

export function Field({
    id,
    field,
    value,
    change,
}: {
    id: string;
    field: ConfigField;
    value?: string;
    change: (value: string) => void;
}) {
    const current = value ?? textValue(field.value);
    const required = field.required && !field.configured;
    const options = optionsOf(field.options);
    const description = field.configured && field.sensitive ? "已配置，留空保持现值。" : field.description;
    const autoComplete = field.sensitive ? "new-password" : "off";
    const title = field.label || id;

    let input: ReactNode;
    if (booleanType(field.type)) {
        const selected = current === "1" ? "true" : current === "0" ? "false" : current;
        input = (
            <select value={selected} required={required} onChange={(e) => change(e.target.value)}>
                <option value="">请选择</option>
                <option value="true">启用</option>
                <option value="false">停用</option>
            </select>
        );
    } else if (options.length) {
        input = (
            <select value={current} required={required} onChange={(e) => change(e.target.value)}>
                <option value="">请选择</option>
                {options.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
        );
    } else if (["json", "textarea", "text"].includes(field.type) && !field.sensitive) {
        input = (
            <textarea value={current} required={required} rows={4} onChange={(e) => change(e.target.value)} />
        );
    } else {
        const masked = field.sensitive || field.type === "password";
        const multiline = ["textarea", "json", "text"].includes(field.type);
        input = multiline ? (
            <textarea
                value={current}
                required={required}
                rows={4}
                placeholder={field.placeholder}
                autoComplete={autoComplete}
                spellCheck={false}
                className={masked ? "settings-secret" : undefined}
                onChange={(e) => change(e.target.value)}
            />
        ) : (
            <input
                value={current}
                required={required}
                placeholder={field.placeholder}
                type={masked ? "password" : numberType(field.type) ? "number" : "text"}
                step={field.type === "integer" ? "1" : "any"}
                autoComplete={autoComplete}
                onChange={(e) => change(e.target.value)}
            />
        );
    }

    return (
        <label>
            {title}
            {input}
            {description && <small>{description}</small>}
        </label>
    );
}

export function configuredValue(text: string, field: ConfigField) {
    if (booleanType(field.type)) return text === "true";
    if (numberType(field.type)) {
        const number = Number(text);
        if (!Number.isFinite(number)) throw new Error(`请核对 ${field.label || "配置"} 的数值。`);
        return number;
    }
    if (field.type === "json") {
        try {
            return JSON.parse(text);
        } catch {
            throw new Error(`请核对 ${field.label || "配置"} 的 JSON 格式。`);
        }
    }
    return text;
}

export function ModalFrame({ label, busy, onClose, children }: PropsWithChildren<{
    label: string;
    busy?: boolean;
    onClose: () => void;
}>) {
    const ref = useRef<HTMLDialogElement>(null);
    useEffect(() => {
        const dialog = ref.current;
        dialog?.showModal();
        return () => dialog?.close();
    }, []);
    return <dialog ref={ref} className="modal-frame" aria-label={label} onCancel={(event) => {
        event.preventDefault();
        if (!busy) onClose();
    }}>{children}</dialog>;
}
