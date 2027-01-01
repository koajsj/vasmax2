import { useEffect, useState, type FormEvent } from "react";
import { Button } from "./components/ui/button";

type SetupState = {
    status: "code_required" | "closed";
} | {
    status: "open";
    node_name: string | null;
    protocol: string | null;
    node_status: "applied" | "pending" | "failed";
    plan: { id: number; name: string; transfer_enable: number; device_limit: number | null } | null;
    user: { username: string | null; must_change_password: boolean } | null;
    device_count: number;
    subscription_ready: boolean;
    portal_url: string;
};

export function InitialSetup({ request, onCreateUser, onNodes }: {
    request: (path: string, init?: RequestInit) => Promise<SetupState>;
    onCreateUser: (planId: number) => void;
    onNodes: () => void;
}) {
    const [state, setState] = useState<SetupState | null>(null);
    const [code, setCode] = useState("");
    const [step, setStep] = useState<number | null>(null);
    const [busy, setBusy] = useState(true);
    const [error, setError] = useState("");
    const [completed, setCompleted] = useState(false);
    const endpoint = "vasmax/initial-setup";

    useEffect(() => {
        const controller = new AbortController();
        void request(endpoint, { signal: controller.signal }).then((data) => {
            if (!controller.signal.aborted) setState(data);
        }).catch((error: Error) => {
            if (!controller.signal.aborted) setError(error.message);
        }).finally(() => {
            if (!controller.signal.aborted) setBusy(false);
        });
        return () => controller.abort();
    }, [request]);

    async function load(action?: "redeem" | "complete") {
        setBusy(true);
        setError("");
        try {
            const data = await request(action ? endpoint + "/" + action : endpoint, action ? {
                method: "POST", body: JSON.stringify(action === "redeem" ? { code: code.trim() } : {}),
            } : undefined);
            setState(data);
            setStep(null);
            if (action === "complete" && data.status === "closed") setCompleted(true);
        } catch (error) {
            setError((error as Error).message);
        } finally {
            if (action === "redeem") setCode("");
            setBusy(false);
        }
    }

    const activeStep = state?.status === "open"
        ? state.node_status !== "applied" || !state.plan ? 1
            : !state.user ? 2
                : state.user.must_change_password || !state.subscription_ready ? 3 : 4
        : 1;
    const shownStep = Math.min(step ?? activeStep, activeStep);
    const plan = state?.status === "open" ? state.plan : null;
    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        void load("redeem");
    };

    return <section className="panel" aria-label="首次设置向导" aria-busy={busy}>
        {error && <p className="alert error" role="alert">{error}</p>}
        {busy && <p role="status">正在确认设置状态…</p>}
        {state?.status === "closed" && <p role="status">{completed ? "设置完成。设备可以在个人中心获取订阅。" : "没有待完成的同机设置。已部署系统可继续使用左侧菜单。"}</p>}
        {state?.status === "code_required" && <form className="toolbar wrap" onSubmit={submit}>
            <label>服务器终端显示的一次性代码
                <input required type="password" autoComplete="off" spellCheck={false} maxLength={64}
                    pattern="[0-9a-f]{64}" value={code} onChange={(event) => setCode(event.target.value)} />
            </label>
            <Button disabled={busy} type="submit">开始设置</Button>
            <Button type="button" variant="outline" disabled={busy} onClick={() => void load()}>重新检查设置状态</Button>
            <p className="subtle">提交后没收到结果，先重新检查。若仍需代码，在 VPS 终端运行 <code>sudo bash /var/lib/vasmax2/current/install.sh vps setup-code</code> 获取新代码。</p>
        </form>}
        {state?.status === "open" && <>
            <h2>第 {shownStep} 步，共 4 步</h2>
            {shownStep === 1 && <>
                <p>确认节点和访问策略</p>
                <p>{state.node_name ?? "节点资料不可用"} · {state.protocol ?? "协议未知"} · {
                    state.node_status === "applied" ? "节点已确认" : state.node_status === "failed" ? "节点报告应用失败" : "等待节点确认"
                }</p>
                <p>{state.plan ? `${state.plan.name} · ${state.plan.transfer_enable} GiB · ${state.plan.device_limit ? `${state.plan.device_limit} 台设备` : "设备数不限"}` : "访问策略不可用"}</p>
                {activeStep === 1 && <Button variant="outline" onClick={onNodes}>查看节点</Button>}
            </>}
            {shownStep === 2 && <>
                <p>为 VPN 创建单独的使用者账号。</p>
                {state.user ? <p>使用者账号已创建：{state.user.username ?? "已有账号"}</p>
                    : plan && <Button onClick={() => onCreateUser(plan.id)}>创建第一个用户</Button>}
            </>}
            {shownStep === 3 && <>
                <p>用刚创建的账号打开个人中心。按提示修改初始密码，然后添加要连 VPN 的设备。</p>
                <p>已添加 {state.device_count} 台设备。{state.subscription_ready ? "已找到节点确认的订阅。" : "节点确认设备后，个人中心会显示订阅链接和二维码。"}</p>
                <Button variant="outline" asChild><a href={state.portal_url} target="_blank" rel="noopener noreferrer">打开个人中心</a></Button>
            </>}
            {shownStep === 4 && <>
                <p>节点已确认，账号已完成初始改密，并且有可用的设备订阅。</p>
                <Button disabled={busy} onClick={() => void load("complete")}>完成设置</Button>
            </>}
            <div className="toolbar wrap">
                <Button variant="outline" disabled={busy || shownStep <= 1} onClick={() => setStep(shownStep - 1)}>上一步</Button>
                <Button variant="outline" disabled={busy || shownStep >= activeStep} onClick={() => setStep(shownStep + 1)}>下一步</Button>
                <Button variant="outline" disabled={busy} onClick={() => void load()}>重新检查</Button>
            </div>
        </>}
        {!state && !busy && <Button variant="outline" onClick={() => void load()}>重试读取</Button>}
    </section>;
}
