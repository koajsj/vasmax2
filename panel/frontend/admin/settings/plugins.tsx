import { ResponsiveTable } from "../ResponsiveTable";
import { useState, type FormEvent } from "react";
import { Button } from "../components/ui/button";
import {
    booleanType,
    configuredValue,
    Feedback,
    Field,
    numberType,
    Pagination,
    post,
    Result,
    textValue,
    useOperation,
    useResource,
    type ConfigField,
    type Props,
} from "./controls";

type Dependency = { name: string; constraint: string; satisfied: boolean };
type Plugin = {
    code: string;
    name: string;
    version: string | null;
    installed_version: string | null;
    description: string;
    type: string;
    can_manage: boolean;
    is_installed: boolean;
    is_enabled: boolean;
    is_protected: boolean;
    need_upgrade: boolean;
    runtime_status: string;
    runtime_error: string | null;
    dependencies: Dependency[];
};

const pluginStates: Record<string, string> = {
    active: "运行中",
    disabled: "已停用",
    not_installed: "未安装",
    unavailable: "代码不可用",
    failed: "加载失败",
};
const pluginTypes: Record<string, string> = { feature: "功能" };

function PluginEditor({
    request,
    plugin,
    close,
    saved,
}: Props & {
    plugin: Plugin;
    close: () => void;
    saved: () => void;
}) {
    const resource = useResource<Record<string, ConfigField>>(
        request,
        `plugin/config?${new URLSearchParams({ code: plugin.code })}`,
    );
    const operation = useOperation();
    const [edits, setEdits] = useState<Record<string, string>>({});

    function save(event: FormEvent) {
        event.preventDefault();
        if (!resource.data || !window.confirm(`保存插件“${plugin.name}”的配置？`)) return;
        void operation.run(async () => {
            const config = Object.fromEntries(
                Object.entries(edits).flatMap(([id, text]) => {
                    const field = resource.data?.[id];
                    if (!field || text === textValue(field.value) || (field.sensitive && !text)) return [];
                    if (!text && (numberType(field.type) || field.type === "json" || booleanType(field.type)))
                        return [[id, null]];
                    return [[id, configuredValue(text, field)]];
                }),
            );
            if (Object.keys(config).length)
                await post(request, "plugin/config", { code: plugin.code, config });
            setEdits({});
            saved();
        }, "插件配置已保存。");
    }

    return (
        <section className="panel settings-editor" aria-label="插件配置">
            <div className="panel-head">
                <h2>{plugin.name} · 配置</h2>
                <Button type="button" variant="ghost" disabled={operation.pending} onClick={close}>
                    关闭
                </Button>
            </div>
            <Feedback error={operation.error} />
            <Result
                {...resource}
                retry={resource.refresh}
                empty={
                    resource.data && Object.keys(resource.data).length === 0
                        ? "此插件没有可编辑配置。"
                        : undefined
                }
            >
                {resource.data && (
                    <form onSubmit={save}>
                        <fieldset disabled={operation.pending}>
                            <div className="form-grid">
                                {Object.entries(resource.data).map(([id, field]) => (
                                    <Field
                                        key={id}
                                        id={id}
                                        field={field}
                                        value={edits[id]}
                                        change={(text) => setEdits((values) => ({ ...values, [id]: text }))}
                                    />
                                ))}
                            </div>
                            <div className="actions">
                                <Button
                                    type="submit"
                                    disabled={
                                        !Object.entries(edits).some(([id, text]) => {
                                            const field = resource.data?.[id];
                                            return (
                                                field &&
                                                text !== textValue(field.value) &&
                                                (!field.sensitive || Boolean(text))
                                            );
                                        })
                                    }
                                >
                                    保存插件配置
                                </Button>
                                <Button type="button" variant="outline" onClick={close}>
                                    取消
                                </Button>
                            </div>
                        </fieldset>
                    </form>
                )}
            </Result>
        </section>
    );
}

export function PluginsPage({ request }: Props) {
    const plugins = useResource<Plugin[]>(request, "plugin/getPlugins");
    const operation = useOperation();
    const [search, setSearch] = useState("");
    const [type, setType] = useState("");
    const [status, setStatus] = useState("");
    const [sort, setSort] = useState("name");
    const [page, setPage] = useState(1);
    const [editor, setEditor] = useState<Plugin | null>(null);
    const visible = (plugins.data ?? [])
        .filter(
            (plugin) =>
                (!type || plugin.type === type) &&
                (!status || plugin.runtime_status === status) &&
                `${plugin.name} ${plugin.code}`.toLowerCase().includes(search.trim().toLowerCase()),
        )
        .sort((left, right) =>
            sort === "name"
                ? left.name.localeCompare(right.name, "zh-CN")
                : left.runtime_status.localeCompare(right.runtime_status) ||
                  left.name.localeCompare(right.name, "zh-CN"),
        );
    const last = Math.max(1, Math.ceil(visible.length / 15));
    const current = Math.min(page, last);

    function mutate(plugin: Plugin, action: "install" | "uninstall" | "enable" | "disable" | "upgrade") {
        const names = {
            install: "安装",
            uninstall: "卸载",
            enable: "启用",
            disable: "停用",
            upgrade: "升级",
        };
        const label = names[action];
        if (!window.confirm(`确认${label}插件“${plugin.name}”？`)) return;
        void operation.run(async () => {
            await post(request, `plugin/${action}`, { code: plugin.code });
            plugins.refresh();
        }, `已提交并完成${label}操作。运行状态见插件列表。`);
    }

    return (
        <section className="panel">
            <div className="panel-head">
                <div>
                    <h2>插件</h2>
                    <p>部署受信任的插件代码后，在此管理安装、启停、升级和配置。</p>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    disabled={operation.pending}
                    onClick={plugins.refresh}
                >
                    刷新
                </Button>
            </div>
            <Feedback error={operation.error} message={operation.message} />
            <div className="toolbar wrap">
                <label>
                    搜索插件{" "}
                    <input
                        value={search}
                        onChange={(event) => {
                            setSearch(event.target.value);
                            setPage(1);
                        }}
                    />
                </label>
                <label>
                    类型
                    <select
                        value={type}
                        onChange={(event) => {
                            setType(event.target.value);
                            setPage(1);
                        }}
                    >
                        <option value="">全部类型</option>
                        {Object.entries(pluginTypes).map(([id, label]) => (
                            <option key={id} value={id}>
                                {label}
                            </option>
                        ))}
                    </select>
                </label>
                <label>
                    运行状态
                    <select
                        value={status}
                        onChange={(event) => {
                            setStatus(event.target.value);
                            setPage(1);
                        }}
                    >
                        <option value="">全部状态</option>
                        {Object.entries(pluginStates).map(([id, label]) => (
                            <option key={id} value={id}>
                                {label}
                            </option>
                        ))}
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
                        <option value="name">名称</option>
                        <option value="state">运行状态</option>
                    </select>
                </label>
            </div>
            <Result
                {...plugins}
                retry={plugins.refresh}
                empty={visible.length === 0 ? "暂无匹配的插件。" : undefined}
            >
                <div><ResponsiveTable label="插件目录">
                    <table className="plugin-table" aria-label="插件目录">
                        <thead>
                            <tr>
                                <th scope="col">插件</th>
                                <th scope="col">运行状态</th>
                                <th scope="col">依赖</th>
                                <th scope="col">操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            {visible.slice((current - 1) * 15, current * 15).map((plugin) => {
                                const dependencies = plugin.dependencies ?? [];
                                const available = plugin.can_manage;
                                const compatible = dependencies.every((dependency) => dependency.satisfied);
                                const locked = operation.pending || editor !== null;
                                return (
                                    <tr key={plugin.code}>
                                        <td>
                                            <strong>{plugin.name || plugin.code}</strong>
                                            <small>
                                                {plugin.code} · {plugin.version ?? "版本未知"} ·{" "}
                                                {pluginTypes[plugin.type] || plugin.type}
                                            </small>
                                            {plugin.need_upgrade && (
                                                <small>已安装 {plugin.installed_version}</small>
                                            )}
                                            {plugin.description && (
                                                <small className="plugin-description">
                                                    {plugin.description}
                                                </small>
                                            )}
                                        </td>
                                        <td>
                                            {pluginStates[plugin.runtime_status] ?? plugin.runtime_status}
                                            <small>{plugin.is_enabled ? "配置为启用" : "配置为停用"}</small>
                                            {plugin.runtime_error && <small>{plugin.runtime_error}</small>}
                                        </td>
                                        <td>
                                            {dependencies.length
                                                ? dependencies.map((dependency) => (
                                                      <small key={dependency.name}>
                                                          {dependency.name} {dependency.constraint} ·{" "}
                                                          {dependency.satisfied ? "已满足" : "未满足"}
                                                      </small>
                                                  ))
                                                : "—"}
                                        </td>
                                        <td>
                                            <div className="inline-actions">
                                                {!plugin.is_installed && available && (
                                                    <button
                                                        type="button"
                                                        disabled={locked || !compatible}
                                                        onClick={() => mutate(plugin, "install")}
                                                    >
                                                        安装
                                                    </button>
                                                )}
                                                {plugin.is_installed && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            disabled={
                                                                locked ||
                                                                (!plugin.is_enabled &&
                                                                    (!available || !compatible))
                                                            }
                                                            onClick={() =>
                                                                mutate(
                                                                    plugin,
                                                                    plugin.is_enabled ? "disable" : "enable",
                                                                )
                                                            }
                                                        >
                                                            {plugin.is_enabled ? "停用" : "启用"}
                                                        </button>
                                                        {available && (
                                                            <button
                                                                type="button"
                                                                disabled={locked}
                                                                onClick={() => setEditor(plugin)}
                                                            >
                                                                配置
                                                            </button>
                                                        )}
                                                        {available && plugin.need_upgrade && (
                                                            <button
                                                                type="button"
                                                                disabled={locked || !compatible}
                                                                onClick={() => mutate(plugin, "upgrade")}
                                                            >
                                                                升级
                                                            </button>
                                                        )}
                                                        {!plugin.is_protected &&
                                                            available &&
                                                            !plugin.is_enabled && (
                                                                <button
                                                                    type="button"
                                                                    disabled={locked}
                                                                    onClick={() =>
                                                                        mutate(plugin, "uninstall")
                                                                    }
                                                                >
                                                                    卸载
                                                                </button>
                                                            )}
                                                    </>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table></ResponsiveTable>
                </div>
                <Pagination page={current} last={last} change={setPage} />
            </Result>
            {editor && (
                <PluginEditor
                    key={editor.code}
                    request={request}
                    plugin={editor}
                    close={() => setEditor(null)}
                    saved={() => {
                        setEditor(null);
                        plugins.refresh();
                        operation.announce("插件配置已保存。");
                    }}
                />
            )}
        </section>
    );
}
