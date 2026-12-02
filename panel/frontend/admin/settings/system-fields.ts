import type { Choice } from "./controls";

export type SettingField = {
    id: string;
    label: string;
    input?: "number" | "boolean" | "secret" | "textarea" | "csv";
    options?: readonly Choice[];
    numberOptions?: boolean;
    description?: string;
    readOnly?: boolean;
};

const challengeModes: Choice[] = [
    { value: "0", label: "关闭" },
    { value: "1", label: "用户登录" },
    { value: "2", label: "管理员登录" },
    { value: "3", label: "用户和管理员登录" },
];
export const option = (value: string, label: string) => ({ value, label });

export const settings: Record<string, { label: string; fields: SettingField[] }> = {
    site: {
        label: "站点",
        fields: [
            { id: "app_name", label: "站点名称" },
            { id: "app_description", label: "站点介绍", input: "textarea" },
            { id: "app_url", label: "站点主地址", description: "使用完整 HTTP(S) 地址。" },
            { id: "subscribe_url", label: "订阅域名", description: "多个地址以逗号分隔。" },
            { id: "logo", label: "站点标志地址" },
            { id: "tos_url", label: "服务条款地址" },
            { id: "currency", label: "币种代码" },
            { id: "currency_symbol", label: "货币符号" },
            { id: "force_https", label: "生成 HTTPS 地址", input: "boolean" },
            { id: "ticket_must_wait_reply", label: "工单回复后才允许继续发送", input: "boolean" },
            { id: "stop_register", label: "自主注册", readOnly: true },
        ],
    },
    safe: {
        label: "登录安全",
        fields: [
            { id: "secure_path", label: "后台路径", description: "8 至 80 个字母、数字、连字符或下划线。" },
            { id: "safe_mode_enable", label: "仅允许配置的站点域名", input: "boolean" },
            { id: "password_limit_enable", label: "限制密码验证失败次数", input: "boolean" },
            { id: "password_limit_count", label: "失败次数上限", input: "number" },
            { id: "password_limit_expire", label: "锁定分钟数", input: "number" },
            { id: "security_card_enable", label: "管理员密保卡", input: "boolean" },
            {
                id: "captcha_enable",
                label: "第三方验证码启用范围",
                options: challengeModes,
                numberOptions: true,
            },
            {
                id: "captcha_type",
                label: "验证码服务商",
                options: [
                    option("recaptcha", "reCAPTCHA v2"),
                    option("recaptcha-v3", "reCAPTCHA v3"),
                    option("turnstile", "Cloudflare Turnstile"),
                ],
            },
            { id: "recaptcha_site_key", label: "reCAPTCHA v2 站点公钥" },
            { id: "recaptcha_key", label: "reCAPTCHA v2 密钥", input: "secret" },
            { id: "recaptcha_v3_site_key", label: "reCAPTCHA v3 站点公钥" },
            { id: "recaptcha_v3_secret_key", label: "reCAPTCHA v3 密钥", input: "secret" },
            { id: "recaptcha_v3_score_threshold", label: "reCAPTCHA v3 最低分（0–1）", input: "number" },
            { id: "turnstile_site_key", label: "Turnstile 站点公钥" },
            { id: "turnstile_secret_key", label: "Turnstile 密钥", input: "secret" },
            {
                id: "local_captcha_char_enable",
                label: "字符验证码启用范围",
                options: challengeModes,
                numberOptions: true,
            },
            {
                id: "local_captcha_math_enable",
                label: "算术验证码启用范围",
                options: challengeModes,
                numberOptions: true,
            },
            {
                id: "local_captcha_charset",
                label: "字符验证码字符集",
                options: [
                    option("number", "数字"),
                    option("upper", "大写字母"),
                    option("lower", "小写字母"),
                    option("mixed", "混合"),
                ],
            },
            {
                id: "local_captcha_length",
                label: "字符验证码长度",
                options: [option("0", "随机"), option("4", "4 位"), option("5", "5 位"), option("6", "6 位")],
                numberOptions: true,
            },
        ],
    },
    subscribe: {
        label: "订阅",
        fields: [
            { id: "subscribe_path", label: "订阅路径" },
            { id: "plan_change_enable", label: "允许用户换套餐", input: "boolean" },
            { id: "surplus_enable", label: "换套餐抵扣剩余价值", input: "boolean" },
            {
                id: "reset_traffic_method",
                label: "流量重置周期",
                options: [
                    option("0", "每月第一天"),
                    option("1", "按到期日每月重置"),
                    option("2", "关闭"),
                    option("3", "每年第一天"),
                    option("4", "按到期日每年重置"),
                ],
                numberOptions: true,
            },
            { id: "show_info_to_server_enable", label: "在订阅中显示账户用量", input: "boolean" },
            { id: "show_protocol_to_server_enable", label: "在节点名称中显示协议", input: "boolean" },
            { id: "default_remind_expire", label: "默认提醒到期", input: "boolean" },
            { id: "default_remind_traffic", label: "默认提醒流量不足", input: "boolean" },
            { id: "new_order_event_id", label: "新订单事件编号", input: "number" },
            { id: "renew_order_event_id", label: "续费订单事件编号", input: "number" },
            { id: "change_order_event_id", label: "更换套餐事件编号", input: "number" },
        ],
    },
    subscribe_template: {
        label: "订阅模板",
        fields: [
            { id: "subscribe_template_singbox", label: "sing-box（JSON）", input: "textarea" },
            { id: "subscribe_template_clash", label: "Clash（YAML）", input: "textarea" },
            { id: "subscribe_template_clashmeta", label: "Clash Meta（YAML）", input: "textarea" },
            { id: "subscribe_template_stash", label: "Stash（YAML）", input: "textarea" },
            { id: "subscribe_template_surge", label: "Surge", input: "textarea" },
            { id: "subscribe_template_surfboard", label: "Surfboard", input: "textarea" },
        ],
    },
    email: {
        label: "邮件",
        fields: [
            { id: "email_template", label: "邮件模板" },
            { id: "email_host", label: "SMTP 主机" },
            { id: "email_port", label: "SMTP 端口", input: "number" },
            { id: "email_username", label: "SMTP 用户名" },
            { id: "email_password", label: "SMTP 密钥", input: "secret" },
            {
                id: "email_encryption",
                label: "连接加密",
                options: [option("tls", "STARTTLS"), option("ssl", "TLS")],
            },
            { id: "email_from_address", label: "发件地址" },
            { id: "remind_mail_enable", label: "启用邮件提醒", input: "boolean" },
        ],
    },
    server: {
        label: "节点通讯",
        fields: [
            { id: "server_token", label: "旧版节点通讯密钥", input: "secret" },
            { id: "server_pull_interval", label: "拉取间隔（秒）", input: "number" },
            { id: "server_push_interval", label: "上报间隔（秒）", input: "number" },
            { id: "server_ws_enable", label: "启用节点 WebSocket", input: "boolean" },
            { id: "server_ws_url", label: "节点 WebSocket 地址" },
            { id: "device_limit_mode", label: "旧版设备限制模式", input: "number" },
        ],
    },
    frontend: {
        label: "前台主题",
        fields: [
            { id: "frontend_theme", label: "前台主题" },
            {
                id: "frontend_theme_sidebar",
                label: "侧边栏配色",
                options: [option("light", "浅色"), option("dark", "深色")],
            },
            {
                id: "frontend_theme_header",
                label: "页首配色",
                options: [option("light", "浅色"), option("dark", "深色")],
            },
            {
                id: "frontend_theme_color",
                label: "主题色",
                options: [
                    option("default", "默认"),
                    option("darkblue", "深蓝"),
                    option("black", "黑"),
                    option("green", "绿"),
                ],
            },
            { id: "frontend_background_url", label: "背景地址" },
        ],
    },
    telegram: {
        label: "Telegram",
        fields: [
            { id: "telegram_bot_enable", label: "启用 Telegram 机器人", input: "boolean" },
            { id: "telegram_bot_token", label: "机器人密钥", input: "secret" },
            { id: "telegram_webhook_url", label: "Webhook 基地址" },
            { id: "telegram_discuss_link", label: "讨论群地址" },
        ],
    },
    invite: {
        label: "推荐与分佣",
        fields: [
            { id: "invite_commission", label: "推荐佣金（%）", input: "number" },
            { id: "invite_gen_limit", label: "邀请码数量", input: "number" },
            { id: "invite_never_expire", label: "邀请码长期有效", input: "boolean" },
            { id: "commission_first_time_enable", label: "只对首单返佣", input: "boolean" },
            { id: "commission_auto_check_enable", label: "自动结算佣金", input: "boolean" },
            { id: "commission_withdraw_limit", label: "最低可提现金额", input: "number" },
            { id: "commission_withdraw_method", label: "提现方式", input: "csv" },
            { id: "withdraw_close_enable", label: "关闭提现", input: "boolean" },
            { id: "commission_distribution_enable", label: "多级分佣", input: "boolean" },
            { id: "commission_distribution_l1", label: "一级分佣（%）", input: "number" },
            { id: "commission_distribution_l2", label: "二级分佣（%）", input: "number" },
            { id: "commission_distribution_l3", label: "三级分佣（%）", input: "number" },
        ],
    },
    app: {
        label: "客户端下载",
        fields: [
            { id: "windows_version", label: "Windows 版本" },
            { id: "windows_download_url", label: "Windows 下载地址" },
            { id: "macos_version", label: "macOS 版本" },
            { id: "macos_download_url", label: "macOS 下载地址" },
            { id: "android_version", label: "Android 版本" },
            { id: "android_download_url", label: "Android 下载地址" },
        ],
    },
};
