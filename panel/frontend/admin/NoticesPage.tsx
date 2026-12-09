import { ResponsiveTable } from "./ResponsiveTable";
import { useState } from "react";
import type { AdminRequest } from "./AdminRoles";
import { Button } from "./components/ui/button";
import { Feedback, ModalFrame, Result, post, timestamp, useOperation, useResource } from "./settings/controls";

type Notice = {
    id: number;
    title: string;
    show: boolean;
    updated_at: number;
    content: string;
    img_url: string | null;
    tags: string[] | null;
};

export function NoticesPage({ request }: { request: AdminRequest }) {
    const contents = useResource<Notice[]>(request, "notice/fetch");
    const operation = useOperation();
    const [editor, setEditor] = useState<"new" | Notice | null>(null);

    function remove(row: Notice) {
        if (!window.confirm(`确定删除公告「${row.title}」？`)) return;
        void operation.run(async () => {
            const result = await post(request, "notice/drop", { id: row.id });
            if (result !== true) throw new Error("服务端未确认删除，请刷新列表核对。");
            contents.refresh();
        }, "公告已删除。");
    }

    return (
        <section className="panel">
            <div className="toolbar wrap">
                <Button type="button" disabled={operation.pending} onClick={() => setEditor("new")}>新建公告</Button>
                <Button type="button" variant="outline" disabled={operation.pending || contents.loading}
                    onClick={contents.refresh}>刷新</Button>
            </div>
            <Feedback error={operation.error} message={operation.message} />
            <Result {...contents} retry={contents.refresh} empty={contents.data?.length === 0 ? "暂无公告。" : undefined}>
                {contents.data && <div><ResponsiveTable label="公告列表">
                    <table>
                        <thead><tr>
                            <th scope="col">标题</th>
                            <th scope="col">可见性</th><th scope="col">更新于</th><th scope="col">操作</th>
                        </tr></thead>
                        <tbody>{contents.data.map((row) => <tr key={row.id}>
                            <td>{row.title}</td>
                            <td>{row.show ? "已发布" : "已隐藏"}</td>
                            <td>{timestamp(row.updated_at)}</td>
                            <td>
                                <div className="toolbar wrap">
                                    <Button type="button" variant="outline" aria-label={`编辑公告 ${row.title}`}
                                        disabled={operation.pending} onClick={() => setEditor(row)}>编辑</Button>
                                    <Button type="button" variant="destructive" aria-label={`删除公告 ${row.title}`}
                                        disabled={operation.pending} onClick={() => remove(row)}>删除</Button>
                                </div>
                            </td>
                        </tr>)}</tbody>
                    </table></ResponsiveTable>
                </div>}
            </Result>
            {editor !== null && <ContentEditor key={editor === "new" ? editor : editor.id}
                request={request} selected={editor}
                onClose={() => setEditor(null)} onSaved={(message) => {
                    setEditor(null);
                    operation.announce(message);
                    contents.refresh();
                }} />}
        </section>
    );
}

function ContentEditor({ request, selected, onClose, onSaved }: {
    request: AdminRequest;
    selected: "new" | Notice;
    onClose: () => void;
    onSaved: (message: string) => void;
}) {
    const operation = useOperation();
    const row = selected === "new" ? null : selected;
    const title = row ? "编辑公告" : "新建公告";

    return (
        <ModalFrame label={title} busy={operation.pending} onClose={onClose}>
            <section className="modal admin-content-editor">
                <div className="panel-head">
                    <h2>{title}</h2>
                    <Button type="button" variant="ghost" disabled={operation.pending} onClick={onClose}>取消</Button>
                </div>
                <Feedback error={operation.error} />
                <ContentForm row={row} pending={operation.pending} onSave={(fields, show) => {
                    void operation.run(async () => {
                        const result = await post(request, "notice/save", { ...fields, ...(row ? { id: row.id } : {}) });
                        if (result !== true) throw new Error("服务端未确认保存，请刷新列表核对。");
                        onSaved(`公告已保存，${show ? "当前已发布" : "当前已隐藏"}。`);
                    }, "");
                }} />
            </section>
        </ModalFrame>
    );
}

function ContentForm({ row, pending, onSave }: {
    row: Notice | null;
    pending: boolean;
    onSave: (fields: object, show: boolean) => void;
}) {
    const [validationError, setValidationError] = useState("");

    return (
        <form onSubmit={(event) => {
            event.preventDefault();
            if (pending) return;
            const form = new FormData(event.currentTarget);
            const read = (key: string) => String(form.get(key) ?? "").trim();
            const show = form.has("show");
            const title = read("title");
            const body = String(form.get("body") ?? "");
            if (!title || !body.trim()) {
                setValidationError("请填写非空的必填字段。");
                return;
            }
            if (new TextEncoder().encode(body).length > 65535) {
                setValidationError("正文字节数超过 65,535，请缩短后再保存。");
                return;
            }
            setValidationError("");
            onSave({
                title,
                show,
                content: body,
                img_url: read("image") || null,
                tags: read("tags").split(/\r?\n/).map((tag) => tag.trim()).filter(Boolean),
            }, show);
        }}>
            <Feedback error={validationError} />
            <label>标题
                <input name="title" defaultValue={row?.title} required maxLength={255} disabled={pending} />
            </label>
            <label>正文
                <textarea name="body" rows={8} defaultValue={row?.content}
                    required disabled={pending} />
            </label>
            <label>图片链接
                <input name="image" type="url" defaultValue={row?.img_url ?? ""} maxLength={255} disabled={pending} />
            </label>
            <label>标签（每行一个）
                <textarea name="tags" rows={3} defaultValue={Array.isArray(row?.tags) ? row.tags.join("\n") : ""} maxLength={255} disabled={pending} />
            </label>
            <label className="check">
                <input name="show" type="checkbox" defaultChecked={row?.show ?? false} disabled={pending} />
                发布给符合可见条件的用户
            </label>
            <div className="modal-actions">
                <Button type="submit" disabled={pending}>{pending ? "正在保存…" : "保存"}</Button>
            </div>
        </form>
    );
}
