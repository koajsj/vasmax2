import { useState, type FormEvent } from "react";
import { Button } from "../components/ui/button";
import {
    Feedback,
    Field,
    post,
    Result,
    textValue,
    useOperation,
    useResource,
    type ConfigField,
    type Props,
    type Value,
} from "./controls";
import { option, settings, type SettingField } from "./system-fields";

type SectionData = Record<string, Value> & { _configured?: Record<string, boolean> };

function settingText(field: SettingField, raw: Value | undefined) {
    if (field.input === "secret" || raw === undefined || raw === null) return "";
    if (field.input === "boolean") return String(raw === true || raw === 1 || raw === "1" || raw === "true");
    if (field.input === "csv" && Array.isArray(raw)) return raw.join(", ");
    return textValue(raw);
}

function settingValue(field: SettingField, value: string) {
    if (field.input === "boolean") return value === "true";
    if (field.input === "number" || field.numberOptions) return value ? Number(value) : null;
    if (field.input === "csv")
        return value
            .split(",")
            .map((item) => item.trim())
            .filter(Boolean);
    return value || null;
}

function SystemConfigEditor({ request, section, setSection }: Props & {
    section: string;
    setSection: (section: string) => void;
}) {
    const group = settings[section];
    const resource = useResource<Record<string, SectionData>>(
        request,
        `config/fetch?${new URLSearchParams({ key: section })}`,
    );
    const templates = useResource<string[]>(
        request,
        section === "email" ? "config/getEmailTemplate" : null,
    );
    const operation = useOperation();
    const [query, setQuery] = useState("");
    const [edits, setEdits] = useState<Record<string, string>>({});
    const [apiPathChanged, setApiPathChanged] = useState(false);
    const data = resource.data?.[section];
    const fields = data ? group.fields.filter(({ id }) => Object.hasOwn(data, id)).map((field) =>
        field.id === "app_url" && data.domain_configured
            ? { ...field, readOnly: true, description: "由部署环境的 APP_URL 指定。" }
            : field,
    ) : [];
    const visible = fields.filter(({ id, label }) =>
        `${label} ${id}`.toLowerCase().includes(query.trim().toLowerCase()),
    );
    const changes = Object.fromEntries(
        fields.flatMap((field) => {
            const next = edits[field.id];
            if (
                next === undefined ||
                next === settingText(field, data?.[field.id]) ||
                (field.input === "secret" && !next.trim()) ||
                field.readOnly
            )
                return [];
            return [[field.id, settingValue(field, next)]];
        }),
    );
    const dirty = Object.keys(changes).length;

    function save(event: FormEvent) {
        event.preventDefault();
        if (!dirty) return;
        const path = typeof changes.secure_path === "string" ? changes.secure_path : "";
        if (Object.hasOwn(changes, "secure_path") && !/^[A-Za-z0-9_-]{8,80}$/.test(path)) {
            operation.reject("后台路径须为 8 至 80 个字母、数字、连字符或下划线。");
            return;
        }
        if (!window.confirm(path ? `保存配置并更新管理 API 前缀？` : `保存${group.label}设置？`))
            return;
        void operation.run(async () => {
            await post(request, "config/save", changes);
            setEdits({});
            if (path) setApiPathChanged(true);
            else resource.refresh();
        }, `${group.label}设置已保存。`);
    }

    function sendTest() {
        if (!window.confirm("发送测试邮件到当前管理员邮箱？")) return;
        void operation.run(async () => {
            await post(request, "config/testSendMail", {});
        }, "测试邮件已提交给邮件服务。");
    }

    function registerWebhook() {
        if (!window.confirm("使用已保存的配置在 Telegram 注册 Webhook？")) return;
        void operation.run(async () => {
            await post(request, "config/setTelegramWebhook", {});
        }, "Telegram Webhook 已设置。");
    }

    return (
        <>
        <div className="toolbar wrap settings-sections" role="group" aria-label="配置分类">
            {Object.entries(settings).map(([id, category]) => (
                <Button type="button" key={id}
                    variant={section === id ? "default" : "outline"}
                    aria-pressed={section === id}
                    disabled={operation.pending}
                    onClick={() => {
                        if (id !== section && (!dirty || window.confirm("放弃当前分类中未保存的更改？"))) {
                            setSection(id);
                        }
                    }}
                >{category.label}</Button>
            ))}
        </div>
        <section className="panel settings-editor" aria-label={group.label}>
            <div className="panel-head">
                <h2>{group.label}</h2>
                <Button
                    type="button"
                    variant="outline"
                    disabled={operation.pending || apiPathChanged}
                    onClick={() => {
                        if (dirty && !window.confirm("放弃未保存的字段并重新加载？")) return;
                        setEdits({});
                        resource.refresh();
                        templates.refresh();
                    }}
                >
                    重新加载
                </Button>
            </div>
            <Feedback error={operation.error} message={operation.message} />
            {apiPathChanged ? (
                <p>
                    管理 API 路径会在面板进程重载后生效。重载后可
                    <a href="/admin/?section=config">重新打开管理后台</a>。
                </p>
            ) : (
                <>
                    {templates.error && <Feedback error={templates.error} />}
                    {data && (
                        <div className="toolbar">
                            <label>
                                搜索本组字段{" "}
                                <input value={query} onChange={(event) => setQuery(event.target.value)} />
                            </label>
                        </div>
                    )}
                    <Result
                        {...resource}
                        retry={resource.refresh}
                        empty={!data ? "此配置组没有可用数据。" : undefined}
                    >
                        <form onSubmit={save}>
                            <fieldset disabled={operation.pending}>
                                {!visible.length && <p className="empty">没有匹配的配置项。</p>}
                                <div
                                    className={
                                        section === "subscribe_template" ? "settings-templates" : "form-grid"
                                    }
                                >
                                    {visible.map((field) => {
                                        const current =
                                            edits[field.id] ?? settingText(field, data?.[field.id]);
                                        const configured = data?._configured?.[field.id];
                                        const options =
                                            field.id === "email_template" && templates.data?.length
                                                ? [
                                                      ...new Set(
                                                          [...templates.data, current].filter(Boolean),
                                                      ),
                                                  ].map((item) => option(item, item))
                                                : field.options;
                                        if (field.readOnly)
                                            return (
                                                <label key={field.id}>
                                                    {field.label}
                                                    <input value={field.id === "stop_register" ? "已关闭" : current} readOnly />
                                                    {field.description && <small>{field.description}</small>}
                                                </label>
                                            );
                                        const metadata: ConfigField = {
                                            label: field.label,
                                            type:
                                                field.input === "secret"
                                                    ? "password"
                                                    : (field.input ?? "string"),
                                            options,
                                            description:
                                                field.description ||
                                                (field.input === "secret"
                                                    ? configured
                                                        ? ""
                                                        : "尚未配置。"
                                                    : undefined),
                                            sensitive: field.input === "secret",
                                            configured,
                                        };
                                        return (
                                            <Field
                                                key={field.id}
                                                id={field.id}
                                                field={metadata}
                                                value={current}
                                                change={(value) =>
                                                    setEdits((previous) => ({
                                                        ...previous,
                                                        [field.id]: value,
                                                    }))
                                                }
                                            />
                                        );
                                    })}
                                </div>
                                <div className="actions">
                                    <Button type="submit" disabled={!dirty}>
                                        {operation.pending ? "处理中…" : "保存更改"}
                                    </Button>
                                    {section === "email" && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            disabled={Boolean(dirty)}
                                            onClick={sendTest}
                                        >
                                            发送测试邮件
                                        </Button>
                                    )}
                                    {section === "telegram" && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            disabled={Boolean(dirty)}
                                            onClick={registerWebhook}
                                        >
                                            设置 Webhook
                                        </Button>
                                    )}
                                </div>
                            </fieldset>
                        </form>
                    </Result>
                </>
            )}
        </section>
        </>
    );
}

export function SystemConfigPage({ request }: Props) {
    const [section, setSection] = useState("site");
    return <SystemConfigEditor key={section} request={request} section={section} setSection={setSection} />;
}
