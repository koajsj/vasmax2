import { useCallback, useEffect, useState } from "react";

type Read<T> = (path: string, init: RequestInit) => Promise<T>;
type Result<T> = { key: string; data: T | null; error: string };

/** A response belongs to its request, never to a later filter or selection. */
export function useScopedRead<T>(path: string | null, read: Read<T>, revision = 0) {
    const [result, setResult] = useState<Result<T> | null>(null);
    const [attempt, setAttempt] = useState(0);
    const key = path === null ? null : JSON.stringify([path, revision, attempt]);
    const current = key !== null && result?.key === key ? result : null;
    const retry = useCallback(() => setAttempt((n) => n + 1), []);

    useEffect(() => {
        if (path === null || key === null) {
            setResult(null);
            return;
        }
        const controller = new AbortController();
        void read(path, { signal: controller.signal }).then((data) => {
            if (!controller.signal.aborted) setResult({ key, data, error: "" });
        }).catch((err: unknown) => {
            if (!controller.signal.aborted) {
                setResult({ key, data: null, error: err instanceof Error && err.message ? err.message : "读取失败，请重试。" });
            }
        });
        return () => controller.abort();
    }, [path, key, read]);

    return { data: current?.data ?? null, error: current?.error ?? "", pending: key !== null && current === null, retry };
}
