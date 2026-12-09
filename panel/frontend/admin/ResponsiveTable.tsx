import { useEffect, useId, useRef, useState, type PropsWithChildren } from "react";

/** Keep dense comparisons scrollable without making the entire document pan. */
export function ResponsiveTable({ label, children }: PropsWithChildren<{ label: string }>) {
    const ref = useRef<HTMLDivElement>(null);
    const hint = useId();
    const [overflow, setOverflow] = useState(false);

    useEffect(() => {
        const region = ref.current;
        if (!region) return;
        const measure = () => setOverflow(region.scrollWidth > region.clientWidth + 1);
        measure();
        const observer = typeof ResizeObserver === "function" ? new ResizeObserver(measure) : null;
        observer?.observe(region);
        const table = region.querySelector("table");
        if (table) observer?.observe(table);
        window.addEventListener("resize", measure);
        return () => {
            observer?.disconnect();
            window.removeEventListener("resize", measure);
        };
    }, []);

    return <div className="table-region">
        {overflow && <p id={hint} className="table-hint">左右滑动可查看其余列</p>}
        <div className="table-wrap" ref={ref} role="region" aria-label={label}
            aria-describedby={overflow ? hint : undefined} tabIndex={overflow ? 0 : undefined}>
            {children}
        </div>
    </div>;
}
