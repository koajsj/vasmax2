/** A regular reCAPTCHA widget is 304px wide; Turnstile needs at least 300px. */
export function captchaWidgetSize(container: HTMLElement): "compact" | "normal" {
    return container.clientWidth < 310 ? "compact" : "normal";
}
