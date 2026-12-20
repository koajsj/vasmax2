type TrafficSample = {
    date?: string;
    upload_bytes?: number | string | null;
    download_bytes?: number | string | null;
    partial_day?: boolean;
};

function sampleValue(value: unknown): number | null {
    if (value == null || value === "") return null;
    const n = Number(value);
    return Number.isFinite(n) && n >= 0 ? n : null;
}

/** The existing table remains the accessible source of exact values. */
export function TrafficSignal({ samples, formatBytes }: {
    samples: TrafficSample[];
    formatBytes: (value: number) => string;
}) {
    const points = samples.flatMap((sample) => typeof sample.date === "string" ? [{
        date: sample.date,
        upload: sampleValue(sample.upload_bytes),
        download: sampleValue(sample.download_bytes),
        partial: sample.partial_day === true,
    }] : []);
    if (!points.some(({ upload, download }) => upload !== null || download !== null)) return null;

    const describe = (value: number | null) => value === null ? "无样本" : formatBytes(value);
    const peak = Math.max(0, ...points.map(({ upload, download }) => Math.max(upload ?? 0, download ?? 0)));
    const height = 108;
    const step = 600 / points.length;
    const bar = Math.min(12, step * .32);
    const axis = (value: number | null) => value === null ? 0 : height * value / (peak || 1);

    return <figure className="traffic-signal" aria-label="节点流量趋势，精确数值见下方表格">
        <figcaption className="signal-caption">
            <span><i className="signal-key signal-key-up" aria-hidden="true" />上传</span>
            <span><i className="signal-key signal-key-down" aria-hidden="true" />下载</span>
            <span>单向峰值 {formatBytes(peak)}</span>
        </figcaption>
        <svg viewBox="0 0 600 116" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            {[0, 36, 72, 108].map((y) => <line className="signal-grid" key={y} x1="0" x2="600" y1={y} y2={y} />)}
            {points.map(({ date, upload, download, partial }, index) => {
                const x = (index + .5) * step;
                return <g key={date + index} opacity={partial ? .58 : 1}>
                    <title>{date}{partial ? "（今日未结束）" : ""} · 上传 {describe(upload)} · 下载 {describe(download)}</title>
                    <rect x={index * step} width={step} height={height} fill="transparent" />
                    {upload !== null && <rect className="signal-up" x={x - bar - step * .055} y={height - axis(upload)} width={bar} height={axis(upload)} rx={Math.min(bar * .22, 2)} />}
                    {download !== null && <rect className="signal-down" x={x + step * .055} y={height - axis(download)} width={bar} height={axis(download)} rx={Math.min(bar * .22, 2)} />}
                    {upload === null && download === null && <line className="signal-missing" x1={x} x2={x} y1={height - 8} y2={height} />}
                </g>;
            })}
        </svg>
        <div className="signal-axis" aria-hidden="true"><span>{points[0].date}</span>{points.length > 1 && <span>{points.at(-1)?.date}</span>}</div>
    </figure>;
}
