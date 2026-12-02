<script setup lang="ts">
import { computed, h, nextTick, onMounted, ref } from "vue";
import { NButton, NSpace, NTag } from "naive-ui";
import QRCode from "qrcode";

type Format = { id: string; name: string; url: string; node_count: number };
type Group = {
    id: string;
    name: string;
    node_count: number;
    nodes: { id: number; name: string }[];
    formats: Format[];
};
type Device = {
    id: string;
    name: string;
    type: string;
    status: string;
    credential_version: number;
    node_sync_status: string;
    last_seen_at?: number | null;
    upload_bytes?: number | null;
    download_bytes?: number | null;
};
type FlowBucket = {
    measurement_status: "observed" | "unavailable";
    upload_bytes: string | null;
    download_bytes: string | null;
    uncertain_upload_bytes: string | null;
    uncertain_download_bytes: string | null;
};
type DeviceTraffic = {
    device_id: string;
    daily: FlowBucket | null;
    monthly: FlowBucket | null;
    total: FlowBucket | null;
};
type Period = {
    warning?: boolean;
    used_bytes: number;
    quota_bytes: number | null;
    remaining_bytes: number | null;
};
type Catalog = {
    account: { username: string | null; email: string | null };
    status: string;
    expired_at: number | null;
    used_bytes: number;
    quota_bytes: number;
    remaining_bytes: number;
    registered_devices: number;
    subscribe_url: string | null;
    formats: Format[];
    groups: Group[];
    period_traffic?: {
        daily: Period;
        monthly: Period;
        measurement_status: string;
    };
};
type Captcha = {
    types: { type: string; provider?: string }[];
    char?: { image: string; captcha_id: string };
    math?: { image: string; captcha_id: string };
};
const auth = ref(sessionStorage.getItem("vasmax_user_auth") || "");
const mustChange = ref(
    sessionStorage.getItem("vasmax_user_force_change") === "1",
);
const login = ref({
    identifier: "",
    password: "",
    char: "",
    math: "",
    external: "",
});
const captcha = ref<Captcha | null>(null);
const page = ref<"subscription" | "devices" | "security">("subscription");
const error = ref("");
const success = ref("");
const busy = ref(false);
const catalog = ref<Catalog | null>(null);
const devices = ref<Device[]>([]);
const deviceTraffic = ref<Record<string, DeviceTraffic>>({});
const trafficError = ref("");
const devicePage = ref(1);
const hasMoreDevices = ref(false);
const selectedDevice = ref("");
const deviceForm = ref({ name: "", type: "other" });
const password = ref({
    old_password: "",
    new_password: "",
    new_password_confirmation: "",
});
const qr = ref({ show: false, title: "", url: "", image: "" });
const thirdParty = computed(() =>
    captcha.value?.types.find((item) => item.type === "third_party"),
);
const captchaHost = ref<HTMLElement | null>(null);
const captchaKey = ref("");
const captchaProvider = ref<any>(null);
const bytes = (value: number | null | undefined) => {
    if (value == null) return "未知";
    if (value === 0) return "0 B";
    const unit = Math.min(Math.floor(Math.log(value) / Math.log(1024)), 4);
    return `${(value / 1024 ** unit).toFixed(unit ? 2 : 0)} ${["B", "KiB", "MiB", "GiB", "TiB"][unit]}`;
};
const date = (value: number | null | undefined) =>
    value ? new Date(value * 1000).toLocaleString() : "长期有效";
const stateName = (state: string) =>
    ({
        active: "正常",
        account_blocked: "已停用",
        no_subscription: "无有效订阅",
        expired: "已过期",
        device_pending: "等待节点确认",
        quota_exhausted: "配额已用尽",
        https_required: "需要 HTTPS",
    })[state] || state;
async function api<T>(path: string, options: RequestInit = {}): Promise<T> {
    const headers = new Headers(options.headers);
    headers.set("Accept", "application/json");
    if (options.body) headers.set("Content-Type", "application/json");
    if (auth.value) headers.set("Authorization", auth.value);
    const response = await fetch(path, {
        ...options,
        headers,
        credentials: "omit",
        cache: "no-store",
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok)
        throw new Error(
            result.message ||
                Object.values(result.errors || {})
                    .flat()
                    .join("，") ||
                `请求失败 (${response.status})`,
        );
    return result.data as T;
}
async function run(action: () => Promise<void>) {
    busy.value = true;
    error.value = "";
    success.value = "";
    try {
        await action();
    } catch (err) {
        error.value = err instanceof Error ? err.message : "请求失败";
    } finally {
        busy.value = false;
    }
}
async function loadCaptcha() {
    captcha.value = await api<Captcha>("/api/v2/captcha/bundle?scene=frontend");
    login.value.char = "";
    login.value.math = "";
    login.value.external = "";
    const provider = thirdParty.value?.provider;
    if (!provider) return;
    const settings = await api<Record<string, string>>(
        "/api/v1/guest/comm/config",
    );
    captchaKey.value =
        settings[
            provider === "turnstile"
                ? "turnstile_site_key"
                : provider === "recaptcha-v3"
                  ? "recaptcha_v3_site_key"
                  : "recaptcha_site_key"
        ] || "";
    if (!captchaKey.value) throw new Error("验证码站点密钥未配置");
    const url =
        provider === "turnstile"
            ? "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit"
            : provider === "recaptcha-v3"
              ? `https://www.google.com/recaptcha/api.js?render=${encodeURIComponent(captchaKey.value)}`
              : "https://www.google.com/recaptcha/api.js?render=explicit";
    await new Promise<void>((resolve, reject) => {
        const script = document.createElement("script");
        script.src = url;
        script.async = true;
        script.defer = true;
        script.onload = () => resolve();
        script.onerror = () => reject(new Error("无法加载验证码服务"));
        document.head.appendChild(script);
    });
    const providers = window as any;
    captchaProvider.value =
        provider === "turnstile" ? providers.turnstile : providers.grecaptcha;
    if (provider !== "recaptcha-v3") {
        await nextTick();
        if (!captchaHost.value) throw new Error("验证码区域不可用");
        captchaHost.value.replaceChildren();
        captchaProvider.value.render(captchaHost.value, {
            sitekey: captchaKey.value,
            callback: (token: string) => {
                login.value.external = token;
            },
            "expired-callback": () => {
                login.value.external = "";
            },
        });
    }
}
async function signIn() {
    await run(async () => {
        const identifier = login.value.identifier.trim();
        const payload: Record<string, unknown> = {
            [identifier.includes("@") ? "email" : "username"]: identifier,
            password: login.value.password,
        };
        for (const kind of ["char", "math"] as const) {
            const item = captcha.value?.[kind];
            if (item) {
                payload[`${kind}_captcha_id`] = item.captcha_id;
                payload[`${kind}_captcha_input`] = login.value[kind];
            }
        }
        if (thirdParty.value) {
            const provider = thirdParty.value.provider;
            if (provider === "recaptcha-v3") {
                await new Promise<void>((resolve) =>
                    captchaProvider.value.ready(resolve),
                );
                login.value.external = await captchaProvider.value.execute(
                    captchaKey.value,
                    { action: "login" },
                );
            }
            payload[
                provider === "turnstile"
                    ? "turnstile_token"
                    : provider === "recaptcha-v3"
                      ? "recaptcha_v3_token"
                      : "recaptcha_data"
            ] = login.value.external;
        }
        try {
            const result = await api<{
                auth_data: string;
                must_change_password: boolean;
            }>("/api/v1/passport/auth/login", {
                method: "POST",
                body: JSON.stringify(payload),
            });
            auth.value = result.auth_data;
            mustChange.value = result.must_change_password;
            sessionStorage.setItem("vasmax_user_auth", result.auth_data);
            sessionStorage.setItem(
                "vasmax_user_force_change",
                result.must_change_password ? "1" : "0",
            );
            login.value.password = "";
            page.value = mustChange.value ? "security" : "subscription";
            if (!mustChange.value) await refresh();
        } catch (err) {
            await loadCaptcha();
            throw err;
        }
    });
}
async function refresh() {
    await loadDevices();
    await loadCatalog();
}
async function loadCatalog() {
    const query = selectedDevice.value
        ? `?device=${encodeURIComponent(selectedDevice.value)}`
        : "";
    catalog.value = await api<Catalog>(`/api/v1/user/subscription${query}`);
}
async function loadDevices() {
    const data = await api<{ items: Device[]; has_more: boolean }>(
        `/api/v2/user/devices?page=${devicePage.value}&per_page=20`,
    );
    devices.value = data.items;
    hasMoreDevices.value = data.has_more;
    try {
        const traffic = await api<{
            timezone: string;
            devices: DeviceTraffic[];
        }>("/api/v2/user/devices/traffic");
        deviceTraffic.value = Object.fromEntries(
            traffic.devices.map((item) => [item.device_id, item]),
        );
        trafficError.value = "";
    } catch {
        deviceTraffic.value = {};
        trafficError.value = "设备流量暂不可用";
    }
}
function signOut() {
    auth.value = "";
    mustChange.value = false;
    catalog.value = null;
    devices.value = [];
    deviceTraffic.value = {};
    sessionStorage.removeItem("vasmax_user_auth");
    sessionStorage.removeItem("vasmax_user_force_change");
    void loadCaptcha();
}
async function logout() {
    await run(async () => {
        await api("/api/v1/passport/auth/logout", { method: "POST" });
        signOut();
    });
}
async function changePassword() {
    await run(async () => {
        await api("/api/v1/user/changePassword", {
            method: "POST",
            body: JSON.stringify(password.value),
        });
        password.value = {
            old_password: "",
            new_password: "",
            new_password_confirmation: "",
        };
        signOut();
        success.value = "密码已修改，请重新登录。";
    });
}
async function showQr(url: string, title: string) {
    await run(async () => {
        qr.value = {
            show: true,
            title,
            url,
            image: await QRCode.toDataURL(url, {
                width: 320,
                margin: 4,
                errorCorrectionLevel: "M",
            }),
        };
    });
}
async function copy(url: string) {
    await run(async () => {
        await navigator.clipboard.writeText(url);
        success.value = "链接已复制";
    });
}
async function resetSubscription() {
    const currentPassword = window.prompt(
        "重置订阅链接会使旧链接失效。请输入当前登录密码确认。",
    );
    if (!currentPassword) return;
    await run(async () => {
        await api("/api/v1/user/subscription/reset", {
            method: "POST",
            body: JSON.stringify({ current_password: currentPassword }),
        });
        await loadCatalog();
        success.value = "订阅链接已重置，旧链接已失效。";
    });
}
function downloadQr() {
    const anchor = document.createElement("a");
    anchor.href = qr.value.image;
    anchor.download = "subscription-qr.png";
    anchor.click();
}
async function changeDevice(
    method: string,
    suffix: string,
    body?: unknown,
    headers?: HeadersInit,
) {
    await run(async () => {
        await api(`/api/v2/user/devices${suffix}`, {
            method,
            headers,
            ...(body ? { body: JSON.stringify(body) } : {}),
        });
        await loadDevices();
        if (
            selectedDevice.value &&
            !devices.value.some(
                (device) =>
                    device.id === selectedDevice.value &&
                    device.status === "enabled",
            )
        )
            selectedDevice.value = "";
        await loadCatalog();
        success.value = "设备信息已更新。节点应用状态请以设备状态为准。";
    });
}
async function addDevice() {
    const key = crypto.randomUUID();
    await changeDevice("POST", "", deviceForm.value, {
        "Idempotency-Key": key,
    });
    if (!error.value) deviceForm.value.name = "";
}
async function renameDevice(device: Device) {
    const name = window.prompt("输入新的设备名称", device.name);
    if (name?.trim())
        await changeDevice("PATCH", `/${device.id}`, { name: name.trim() });
}
async function toggleDevice(device: Device) {
    if (
        window.confirm(
            device.status === "enabled"
                ? `停用设备“${device.name}”？当前设备凭证将失效。`
                : `恢复设备“${device.name}”？请在节点确认后重新导入订阅。`,
        )
    )
        await changeDevice("PUT", `/${device.id}/state`, {
            enabled: device.status !== "enabled",
            expected_credential_version: device.credential_version,
        });
}
async function rotateDevice(device: Device) {
    if (window.confirm(`重置“${device.name}”的设备凭证？`))
        await changeDevice("POST", `/${device.id}/rotate`, {
            expected_credential_version: device.credential_version,
        });
}
async function removeDevice(device: Device) {
    if (window.confirm(`撤销设备“${device.name}”？此操作会保留历史记录。`))
        await changeDevice("DELETE", `/${device.id}`);
}
const columns = [
    {
        title: "设备",
        key: "name",
        render: (row: Device) =>
            h("div", [
                h("strong", row.name),
                h("div", { class: "muted" }, row.type),
            ]),
    },
    {
        title: "状态",
        key: "status",
        render: (row: Device) =>
            h(
                NTag,
                {
                    size: "small",
                    type: row.status === "enabled" ? "success" : "default",
                },
                {
                    default: () =>
                        row.status === "enabled" ? "已启用" : "已停用",
                },
            ),
    },
    {
        title: "节点同步",
        key: "node_sync_status",
        render: (row: Device) =>
            ({
                unavailable: "不可用",
                pending: "等待节点",
                applied: "已应用",
                partial: "部分应用",
                failed: "失败",
            })[row.node_sync_status] || row.node_sync_status,
    },
    {
        title: "最近流量采样",
        key: "last_seen_at",
        render: (row: Device) =>
            row.last_seen_at ? date(row.last_seen_at) : "未知",
    },
    ...(["daily", "monthly", "total"] as const).map((period) => ({
        title: {
            daily: "今日上行 / 下行 / 合计",
            monthly: "本月上行 / 下行 / 合计",
            total: "累计上行 / 下行 / 合计",
        }[period],
        key: `traffic_${period}`,
        render: (row: Device) => {
            const bucket = deviceTraffic.value[row.id]?.[period];
            if (
                !bucket ||
                bucket.measurement_status === "unavailable" ||
                bucket.upload_bytes === null ||
                bucket.download_bytes === null
            )
                return "未知";
            const uncertain =
                BigInt(bucket.uncertain_upload_bytes || "0") > 0n ||
                BigInt(bucket.uncertain_download_bytes || "0") > 0n;
            const total =
                BigInt(bucket.upload_bytes) + BigInt(bucket.download_bytes);
            return `${bucket.upload_bytes} / ${bucket.download_bytes} / ${total} B${uncertain ? "（另有未确认字节）" : ""}`;
        },
    })),
    {
        title: "操作",
        key: "actions",
        render: (row: Device) =>
            h(
                NSpace,
                { size: 4 },
                {
                    default: () => [
                        h(
                            NButton,
                            { text: true, onClick: () => renameDevice(row) },
                            { default: () => "改名" },
                        ),
                        h(
                            NButton,
                            { text: true, onClick: () => toggleDevice(row) },
                            {
                                default: () =>
                                    row.status === "enabled" ? "停用" : "启用",
                            },
                        ),
                        h(
                            NButton,
                            {
                                text: true,
                                disabled: row.status !== "enabled",
                                onClick: () => rotateDevice(row),
                            },
                            { default: () => "重置凭证" },
                        ),
                        h(
                            NButton,
                            {
                                text: true,
                                type: "error",
                                onClick: () => removeDevice(row),
                            },
                            { default: () => "撤销" },
                        ),
                    ],
                },
            ),
    },
];
async function shareNode(id: number, protocol: string, name: string) {
    await run(async () => {
        const result = await api<{ uri: string }>(
            "/api/v1/user/subscription/share",
            {
                method: "POST",
                body: JSON.stringify({
                    node_id: id,
                    protocol,
                    device: selectedDevice.value || null,
                }),
            },
        );
        qr.value = {
            show: true,
            title: name,
            url: result.uri,
            image: await QRCode.toDataURL(result.uri, {
                width: 320,
                margin: 4,
                errorCorrectionLevel: "M",
            }),
        };
    });
}
onMounted(async () => {
    await run(async () => {
        if (!auth.value) return loadCaptcha();
        try {
            const state = await api<{ must_change_password: boolean }>(
                "/api/v1/user/checkLogin",
            );
            mustChange.value = state.must_change_password;
            if (mustChange.value) page.value = "security";
            else await refresh();
        } catch {
            signOut();
            await loadCaptcha();
        }
    });
});
</script>

<template>
    <n-config-provider>
        <div v-if="!auth" class="login-shell">
            <div class="login-title">
                <span class="mark">V</span
                ><span>VasmaX <small>账户中心</small></span>
            </div>
            <n-card class="login-card" title="登录账户" :bordered="false">
                <p class="muted">请输入管理员分配的用户名或邮箱。</p>
                <n-alert v-if="error" type="error" class="notice">{{
                    error
                }}</n-alert>
                <n-alert v-if="success" type="success" class="notice">{{
                    success
                }}</n-alert>
                <n-form @submit.prevent="signIn">
                    <n-form-item label="用户名或邮箱"
                        ><n-input
                            v-model:value="login.identifier"
                            autocomplete="username"
                    /></n-form-item>
                    <n-form-item label="密码"
                        ><n-input
                            v-model:value="login.password"
                            type="password"
                            show-password-on="click"
                            autocomplete="current-password"
                            @keyup.enter="signIn"
                    /></n-form-item>
                    <template
                        v-for="kind in ['char', 'math'] as const"
                        :key="kind"
                    >
                        <n-form-item
                            v-if="captcha?.[kind]"
                            :label="
                                kind === 'char' ? '字符验证码' : '算术验证码'
                            "
                        >
                            <div class="captcha-row">
                                <img
                                    :src="captcha[kind]?.image"
                                    alt="验证码"
                                /><n-input
                                    v-model:value="login[kind]"
                                    placeholder="输入验证码"
                                />
                            </div>
                        </n-form-item>
                    </template>
                    <n-form-item
                        v-if="
                            thirdParty && thirdParty.provider !== 'recaptcha-v3'
                        "
                        label="安全验证"
                        ><div ref="captchaHost"></div
                    ></n-form-item>
                    <n-button
                        type="primary"
                        attr-type="submit"
                        block
                        :loading="busy"
                        >登录</n-button
                    >
                </n-form>
                <n-button
                    v-if="captcha?.char || captcha?.math"
                    text
                    @click="loadCaptcha"
                    >更换验证码</n-button
                >
            </n-card>
        </div>
        <div v-else class="layout">
            <aside class="sidebar">
                <div class="brand">
                    <span class="mark">V</span>
                    <div><strong>VasmaX</strong><small>账户中心</small></div>
                </div>
                <nav>
                    <button
                        :class="{ active: page === 'subscription' }"
                        :disabled="mustChange"
                        @click="page = 'subscription'"
                    >
                        订阅中心</button
                    ><button
                        :class="{ active: page === 'devices' }"
                        :disabled="mustChange"
                        @click="page = 'devices'"
                    >
                        我的设备</button
                    ><button
                        :class="{ active: page === 'security' }"
                        @click="page = 'security'"
                    >
                        账户安全
                    </button>
                </nav>
                <div class="sidebar-bottom">
                    <a href="/">返回原用户页面</a
                    ><button @click="logout">退出登录</button>
                </div>
            </aside>
            <main class="main">
                <header>
                    <div>
                        <div class="eyebrow">账户中心</div>
                        <h1>
                            {{
                                page === "subscription"
                                    ? "订阅中心"
                                    : page === "devices"
                                      ? "我的设备"
                                      : "账户安全"
                            }}
                        </h1>
                    </div>
                    <span v-if="catalog" class="identity">{{
                        catalog.account.username || catalog.account.email
                    }}</span>
                </header>
                <n-alert
                    v-if="error"
                    type="error"
                    closable
                    class="notice"
                    @close="error = ''"
                    >{{ error }}</n-alert
                >
                <n-alert
                    v-if="success"
                    type="success"
                    closable
                    class="notice"
                    @close="success = ''"
                    >{{ success }}</n-alert
                >
                <n-alert v-if="mustChange" type="warning" class="notice"
                    >首次登录请先修改初始密码。</n-alert
                >
                <n-spin :show="busy">
                    <template v-if="page === 'subscription' && catalog">
                        <section class="overview">
                            <div>
                                <span>账户状态</span
                                ><strong>{{
                                    stateName(catalog.status)
                                }}</strong>
                            </div>
                            <div>
                                <span>账户到期</span
                                ><strong>{{ date(catalog.expired_at) }}</strong>
                            </div>
                            <div>
                                <span>已用 / 总流量</span
                                ><strong
                                    >{{ bytes(catalog.used_bytes) }} /
                                    {{ bytes(catalog.quota_bytes) }}</strong
                                >
                            </div>
                            <div>
                                <span>剩余流量</span
                                ><strong>{{
                                    bytes(catalog.remaining_bytes)
                                }}</strong>
                            </div>
                            <div>
                                <span>登记设备</span
                                ><strong>{{
                                    catalog.registered_devices
                                }}</strong>
                            </div>
                            <div>
                                <span>在线设备</span><strong>未知</strong>
                            </div>
                        </section>
                        <section v-if="catalog.period_traffic" class="periods">
                            <p>
                                日用量
                                {{
                                    bytes(
                                        catalog.period_traffic.daily.used_bytes,
                                    )
                                }}
                                /
                                {{
                                    catalog.period_traffic.daily.quota_bytes ==
                                    null
                                        ? "不限额"
                                        : bytes(
                                              catalog.period_traffic.daily
                                                  .quota_bytes,
                                          )
                                }}
                            </p>
                            <p>
                                月用量
                                {{
                                    bytes(
                                        catalog.period_traffic.monthly
                                            .used_bytes,
                                    )
                                }}
                                /
                                {{
                                    catalog.period_traffic.monthly
                                        .quota_bytes == null
                                        ? "不限额"
                                        : bytes(
                                              catalog.period_traffic.monthly
                                                  .quota_bytes,
                                          )
                                }}
                            </p>
                            <small
                                >UTC 周期，数据可能因节点延迟上报而不完整。{{
                                    catalog.period_traffic.daily.warning ||
                                    catalog.period_traffic.monthly.warning
                                        ? "当前周期已使用至少 80% 的配置配额。"
                                        : ""
                                }}</small
                            >
                        </section>
                        <div class="section-head">
                            <div>
                                <h2>订阅链接</h2>
                                <p>在客户端添加订阅后即可更新节点。</p>
                            </div>
                            <n-space
                                ><n-button @click="run(refresh)">刷新</n-button
                                ><n-button @click="resetSubscription"
                                    >重置链接</n-button
                                ></n-space
                            >
                        </div>
                        <div class="device-choice">
                            <span>订阅身份</span
                            ><n-select
                                v-model:value="selectedDevice"
                                :options="[
                                    { label: '账户凭证', value: '' },
                                    ...devices
                                        .filter(
                                            (item) => item.status === 'enabled',
                                        )
                                        .map((item) => ({
                                            label: item.name,
                                            value: item.id,
                                        })),
                                ]"
                                @update:value="run(loadCatalog)"
                            /><small v-if="selectedDevice"
                                >链接仅包含已确认当前凭证且近期有心跳的节点。</small
                            >
                        </div>
                        <div v-if="catalog.subscribe_url" class="link-row">
                            <div>
                                <strong>自动识别</strong
                                ><code>{{ catalog.subscribe_url }}</code>
                            </div>
                            <n-space
                                ><n-button
                                    size="small"
                                    @click="copy(catalog.subscribe_url!)"
                                    >复制</n-button
                                ><n-button
                                    size="small"
                                    @click="
                                        showQr(
                                            catalog.subscribe_url!,
                                            '自动识别订阅',
                                        )
                                    "
                                    >二维码</n-button
                                ></n-space
                            >
                        </div>
                        <div
                            v-for="format in catalog.formats"
                            :key="format.id"
                            class="link-row"
                        >
                            <div>
                                <strong>{{ format.name }}</strong
                                ><span class="muted"
                                    >{{ format.node_count }} 个节点</span
                                ><code>{{ format.url }}</code>
                            </div>
                            <n-space
                                ><n-button
                                    size="small"
                                    @click="copy(format.url)"
                                    >复制</n-button
                                ><n-button
                                    size="small"
                                    @click="showQr(format.url, format.name)"
                                    >二维码</n-button
                                ></n-space
                            >
                        </div>
                        <div class="section-head">
                            <div>
                                <h2>可用协议</h2>
                                <p>按账户授权和节点配置显示。</p>
                            </div>
                        </div>
                        <div v-if="!catalog.groups.length" class="empty">
                            当前没有可用协议。
                        </div>
                        <div
                            v-for="group in catalog.groups"
                            :key="group.id"
                            class="protocol"
                        >
                            <div class="protocol-title">
                                <strong>{{ group.name }}</strong
                                ><span>{{ group.node_count }} 个节点</span>
                            </div>
                            <div
                                v-for="format in group.formats"
                                :key="format.id"
                                class="format"
                            >
                                <span>{{ format.name }}</span
                                ><n-space
                                    ><n-button text @click="copy(format.url)"
                                        >复制链接</n-button
                                    ><n-button
                                        text
                                        @click="
                                            showQr(
                                                format.url,
                                                `${group.name} · ${format.name}`,
                                            )
                                        "
                                        >二维码</n-button
                                    ></n-space
                                >
                            </div>
                            <details>
                                <summary>单节点分享</summary>
                                <div
                                    v-for="node in group.nodes"
                                    :key="node.id"
                                    class="format"
                                >
                                    <span>{{ node.name }}</span
                                    ><n-button
                                        text
                                        @click="
                                            shareNode(
                                                node.id,
                                                group.id,
                                                node.name,
                                            )
                                        "
                                        >查看分享链接</n-button
                                    >
                                </div>
                            </details>
                        </div>
                        <div class="help">
                            将链接复制到客户端的订阅管理页面，或使用客户端扫描二维码。单节点分享仅包含所选节点。
                        </div>
                    </template>
                    <template v-else-if="page === 'devices'"
                        ><div class="section-head">
                            <div>
                                <h2>设备列表</h2>
                                <p>
                                    管理属于此账户的设备。流量和在线状态以实际采集结果为准。
                                </p>
                            </div>
                        </div>
                        <div class="device-add">
                            <n-input
                                v-model:value="deviceForm.name"
                                placeholder="设备名称"
                            /><n-select
                                v-model:value="deviceForm.type"
                                :options="[
                                    { label: '手机', value: 'phone' },
                                    { label: '电脑', value: 'computer' },
                                    { label: '平板', value: 'tablet' },
                                    { label: '其他', value: 'other' },
                                ]"
                            /><n-button
                                type="primary"
                                :disabled="!deviceForm.name.trim()"
                                @click="addDevice"
                                >添加设备</n-button
                            >
                        </div>
                        <n-data-table
                            :columns="columns"
                            :data="devices"
                            :bordered="false"
                            :scroll-x="1120"
                        />
                        <div class="pagination">
                            <n-button
                                size="small"
                                :disabled="devicePage <= 1"
                                @click="
                                    devicePage--;
                                    run(loadDevices);
                                "
                                >上一页</n-button
                            ><span>第 {{ devicePage }} 页</span
                            ><n-button
                                size="small"
                                :disabled="!hasMoreDevices"
                                @click="
                                    devicePage++;
                                    run(loadDevices);
                                "
                                >下一页</n-button
                            >
                        </div>
                        <p class="muted">
                            {{
                                trafficError ||
                                "时间边界为 UTC。采集覆盖不完整时，流量可能尚未全部上报。"
                            }}
                        </p></template
                    >
                    <template v-else-if="page === 'security'"
                        ><div class="security">
                            <h2>修改登录密码</h2>
                            <p class="muted">
                                密码修改后需要重新登录。设备凭证和订阅链接保持独立。
                            </p>
                            <n-form @submit.prevent="changePassword"
                                ><n-form-item label="当前密码"
                                    ><n-input
                                        v-model:value="password.old_password"
                                        type="password"
                                        show-password-on="click" /></n-form-item
                                ><n-form-item label="新密码"
                                    ><n-input
                                        v-model:value="password.new_password"
                                        type="password"
                                        show-password-on="click"
                                        placeholder="至少 12 位，包含大小写字母、数字和符号" /></n-form-item
                                ><n-form-item label="确认新密码"
                                    ><n-input
                                        v-model:value="
                                            password.new_password_confirmation
                                        "
                                        type="password"
                                        show-password-on="click" /></n-form-item
                                ><n-button
                                    type="primary"
                                    attr-type="submit"
                                    :disabled="
                                        !password.old_password ||
                                        !password.new_password ||
                                        !password.new_password_confirmation
                                    "
                                    >修改密码</n-button
                                ></n-form
                            >
                        </div></template
                    >
                </n-spin>
            </main>
        </div>
        <n-modal
            v-model:show="qr.show"
            preset="card"
            :title="qr.title"
            class="qr-modal"
            ><div class="qr-content">
                <img :src="qr.image" alt="订阅二维码" /><code>{{ qr.url }}</code
                ><n-space
                    ><n-button @click="copy(qr.url)">复制链接</n-button
                    ><n-button type="primary" @click="downloadQr"
                        >下载 PNG</n-button
                    ></n-space
                >
            </div></n-modal
        >
    </n-config-provider>
</template>
