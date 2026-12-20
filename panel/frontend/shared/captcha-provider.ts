export type CaptchaApi = {
    render(element: HTMLElement, options: Record<string, unknown>): void;
    ready(callback: () => void): void;
    execute(key: string, options: { action: string }): Promise<string>;
};

const captchaWindow = window as Window & { turnstile?: CaptchaApi; grecaptcha?: CaptchaApi };
const providerLoads = new Map<string, Promise<CaptchaApi>>();
const captchaTimeoutMs = 15_000;

async function waitForCaptcha<T>(operation: Promise<T>): Promise<T> {
    let timer: number | undefined;
    try {
        return await Promise.race([
            operation,
            new Promise<never>((_, reject) => {
                timer = window.setTimeout(() => reject(new Error("验证码服务超时，请重试。")), captchaTimeoutMs);
            }),
        ]);
    } finally {
        window.clearTimeout(timer);
    }
}

export async function loadCaptcha(provider: string, siteKey: string): Promise<CaptchaApi> {
    const isTurnstile = provider === "turnstile";
    if (!isTurnstile && provider !== "recaptcha" && provider !== "recaptcha-v3") {
        throw new Error("验证码类型无效。");
    }
    if (!siteKey) throw new Error("验证码站点密钥未配置。");

    const url = isTurnstile
        ? "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit"
        : "https://www.google.com/recaptcha/api.js?render="
            + (provider === "recaptcha-v3" ? encodeURIComponent(siteKey) : "explicit");
    const pending = providerLoads.get(url);
    if (pending) return pending;

    const script = document.createElement("script");
    script.src = url;
    script.async = true;
    const loading = waitForCaptcha(new Promise<CaptchaApi>((resolve, reject) => {
        script.onload = () => {
            const client = isTurnstile ? captchaWindow.turnstile : captchaWindow.grecaptcha;
            if (!client || typeof client.ready !== "function") {
                reject(new Error("验证码服务不可用，请重试。"));
                return;
            }
            client.ready(() => resolve(client));
        };
        script.onerror = () => reject(new Error("验证码加载失败，请重试。"));
        document.head.append(script);
    })).catch((error: unknown) => {
        script.remove();
        providerLoads.delete(url);
        throw error;
    });
    providerLoads.set(url, loading);
    return loading;
}

export async function requestRecaptchaToken(client: CaptchaApi, siteKey: string): Promise<string> {
    const token = await waitForCaptcha(client.execute(siteKey, { action: "login" }));
    if (!token) throw new Error("验证码服务未返回凭据，请重试。");
    return token;
}
