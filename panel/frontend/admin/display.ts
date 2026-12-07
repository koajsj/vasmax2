export const number = (v: unknown) =>
    v == null ? "—" : Number(v).toLocaleString("zh-CN");
export const bytes = (v: unknown) => {
    if (v == null) return "—";
    const n = Number(v);
    if (!Number.isFinite(n)) return "—";
    if (n < 1024) return `${n} B`;
    const units = ["KiB", "MiB", "GiB", "TiB", "PiB"];
    let value = n / 1024;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return `${value.toFixed(2)} ${units[unit]}`;
};
export const combinedBytes = (upload: unknown, download: unknown) =>
    upload == null || download == null ? "—" : bytes(Number(upload) + Number(download));
export const date = (v: unknown) =>
    v ? new Date(Number(v) * 1000).toLocaleString("zh-CN") : "—";
export const stateLabel = (v: string) =>
    (
        ({
            active: "正常",
            enabled: "正常",
            suspended: "停用",
            banned: "封禁",
            closed: "已关闭",
            expired: "已到期",
        }) as Record<string, string>
    )[v] ||
    v ||
    "—";
