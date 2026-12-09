import { captchaWidgetSize } from "../shared/captcha-size";
import Alpine from "@alpinejs/csp";
import "./portal.css";

type ElementScope = { $root: HTMLElement };
type CaptchaApi = {
    render(element: HTMLElement, options: Record<string, unknown>): void;
    ready(callback: () => void): void;
    execute(key: string, options: { action: string }): Promise<string>;
};
const captchaWindow = window as Window & { turnstile?: CaptchaApi; grecaptcha?: CaptchaApi };
const mailFragment = new URLSearchParams(window.location.hash.slice(1).replace(/^\/login\?/, ""));
if (mailFragment.has("verify")) {
    window.history.replaceState(window.history.state, "", location.pathname + location.search);
}

Alpine.data("passwordField", () => ({
    visible: false,
    toggle() {
        this.visible = !this.visible;
    },
}));

Alpine.data("portalForm", () => ({
    busy: false,
    submit(event: SubmitEvent) {
        const form = event.currentTarget as HTMLFormElement;
        const confirmation = form.dataset.confirm;
        if (this.busy || (confirmation && !window.confirm(confirmation))) {
            event.preventDefault();
            return;
        }
        if (form.dataset.registrationName !== undefined) {
            const values = new FormData(form);
            if (values.get("name") !== form.dataset.registrationName || values.get("type") !== form.dataset.registrationType) {
                form.querySelector<HTMLInputElement>("input[name=registration_key]")!.value = crypto.randomUUID();
            }
        }
        this.busy = true;
    },
}));

Alpine.data("mailExchange", () => ({
    ready: false,
    init(this: ElementScope & { ready: boolean }) {
        const verify = mailFragment.get("verify");
        mailFragment.delete("verify");
        if (!verify || !/^[A-Za-z0-9]{1,64}$/.test(verify)) return;
        this.$root.querySelector<HTMLInputElement>("input[name=verify]")!.value = verify;
        this.$root.querySelector<HTMLInputElement>("input[name=redirect]")!.value = mailFragment.get("redirect") || "";
        this.ready = true;
    },
}));

Alpine.data("loginForm", () => ({
    busy: false,
    ready: false,
    error: "",
    provider: "",
    key: "",
    client: undefined as CaptchaApi | undefined,
    async init(this: ElementScope & { provider: string; key: string; ready: boolean; error: string; client?: CaptchaApi }) {
        const form = this.$root;
        this.provider = form.dataset.provider || "";
        this.key = form.dataset.siteKey || "";
        if (!this.provider) {
            this.ready = true;
            return;
        }
        if (!this.key) {
            this.error = "验证码服务尚未配置，请联系管理员。";
            return;
        }
        const script = document.createElement("script");
        script.src = this.provider === "turnstile"
            ? "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit"
            : "https://www.google.com/recaptcha/api.js?render=" + (this.provider === "recaptcha-v3" ? encodeURIComponent(this.key) : "explicit");
        script.async = true;
        try {
            await new Promise<void>((resolve, reject) => {
                script.onload = () => resolve();
                script.onerror = () => reject(new Error("验证码加载失败，请刷新后重试。"));
                document.head.append(script);
            });
            this.client = this.provider === "turnstile" ? captchaWindow.turnstile : captchaWindow.grecaptcha;
            if (!this.client) throw new Error("验证码服务不可用，请刷新后重试。");
            if (this.provider === "recaptcha-v3") {
                await new Promise<void>((resolve) => this.client!.ready(resolve));
                this.ready = true;
                return;
            }
            const input = form.querySelector<HTMLInputElement>("[data-external-token]")!;
            const reset = () => {
                input.value = "";
                this.ready = false;
            };
            const widget = form.querySelector<HTMLElement>("[data-captcha-widget]");
            if (!widget) throw new Error("验证码区域不可用");
            this.client.render(widget, {
                sitekey: this.key,
                size: captchaWidgetSize(widget),
                "response-field": false,
                callback: (token: string) => {
                    input.value = token;
                    this.ready = true;
                },
                "expired-callback": reset,
                "error-callback": () => {
                    reset();
                    this.error = "验证码失效，请刷新后重试。";
                },
            });
        } catch (error) {
            this.error = error instanceof Error ? error.message : "验证码加载失败。";
        }
    },
    async submit(event: SubmitEvent) {
        if (this.busy || !this.ready) {
            event.preventDefault();
            return;
        }
        this.busy = true;
        if (this.provider !== "recaptcha-v3") return;
        event.preventDefault();
        const form = event.currentTarget as HTMLFormElement;
        try {
            const input = form.querySelector<HTMLInputElement>("[data-external-token]")!;
            input.value = await this.client!.execute(this.key, { action: "login" });
            form.submit();
        } catch {
            this.error = "验证码验证失败，请刷新后重试。";
            this.busy = false;
        }
    },
}));

Alpine.data("credentialTools", () => ({
    busy: false,
    feedback: "",
    url: "",
    png: "",
    title: "",
    statusElement: null as HTMLOutputElement | null,
    async reveal(this: ElementScope & {
        busy: boolean; feedback: string; url: string; png: string; title: string;
        statusElement: HTMLOutputElement | null; copy(): Promise<boolean>; download(): void;
    }, event: SubmitEvent) {
        if (this.busy) return;
        const form = event.currentTarget as HTMLFormElement;
        const mode = event.submitter?.getAttribute("value") ?? "view";
        const dialog = this.$root.querySelector<HTMLDialogElement>("dialog")!;
        this.busy = true;
        this.feedback = "";
        if (this.statusElement) this.statusElement.value = "";
        const status = form.querySelector<HTMLOutputElement>("output")!;
        this.statusElement = status;
        status.value = "正在获取链接…";
        try {
            const response = await fetch(form.action, {
                method: "POST",
                body: new FormData(form),
                headers: { Accept: "application/json" },
                credentials: "same-origin",
                cache: "no-store",
                referrerPolicy: "no-referrer",
            });
            if ([401, 419].includes(response.status)) {
                window.location.reload();
                return;
            }
            const data = await response.json().catch(() => null) as {
                data?: { url?: string; uri?: string }; message?: string; errors?: Record<string, string[]>;
            } | null;
            const link = data?.data?.url || data?.data?.uri;
            if (!response.ok || !link) {
                const details = Object.values(data?.errors ?? {}).flat().join("，");
                throw new Error(details || data?.message || "链接暂不可用，请刷新订阅目录后重试。");
            }
            status.value = "";
            this.url = link;
            this.title = form.dataset.title || "订阅链接";
            if (mode === "copy") {
                if (await this.copy()) {
                    status.value = this.feedback;
                    this.url = "";
                } else {
                    dialog.showModal();
                }
            } else if (mode === "qr" || mode === "download") {
                this.feedback = "正在生成二维码…";
                dialog.showModal();
                const { default: qrCode } = await import("qrcode");
                const png = await qrCode.toDataURL(link, { width: 360, margin: 4, errorCorrectionLevel: "M" });
                if (dialog.open) {
                    this.png = png;
                    this.feedback = "二维码已生成。";
                    if (mode === "download") this.download();
                }
            } else {
                dialog.showModal();
            }
        } catch (error) {
            if (dialog.open) {
                this.feedback = "二维码生成失败。可在下方手动复制链接。";
            } else {
                status.value = error instanceof Error ? error.message : "链接暂不可用。";
            }
        } finally {
            this.busy = false;
        }
    },
    async copy() {
        try {
            await navigator.clipboard.writeText(this.url);
            this.feedback = "链接已复制。";
            return true;
        } catch {
            this.feedback = "无法访问剪贴板，请选择链接文本并复制。";
            return false;
        }
    },
    download() {
        if (!this.png) return;
        const link = document.createElement("a");
        link.download = "vasmax-subscription.png";
        link.href = this.png;
        link.click();
    },
    clear() {
        this.url = "";
        this.png = "";
        this.title = "";
        this.feedback = "";
    },
}));

window.addEventListener("pageshow", (event) => {
    if (event.persisted) window.location.reload();
});

Alpine.start();
