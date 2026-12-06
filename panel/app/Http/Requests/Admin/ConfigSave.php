<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ConfigSave extends FormRequest
{
    const RULES = [
        // site
        'logo' => 'nullable|url:http,https|max:2048',
        'force_https' => 'boolean',
        'app_name' => 'sometimes|required|string|max:255',
        'app_description' => 'nullable|string|max:4000',
        'app_url' => 'nullable|url:http,https|max:2048',
        'subscribe_url' => 'nullable|string|max:4096',
        'tos_url' => 'nullable|url:http,https|max:2048',
        // subscribe
        'reset_traffic_method' => 'in:0,1,2,3,4',
        'show_protocol_to_server_enable' => 'boolean',
        'subscribe_path' => 'sometimes|required|string|max:64|regex:/\A[A-Za-z0-9_-]+\z/i',
        // server
        'server_token' => 'nullable|string|min:16|max:512',
        'server_api_prefix' => 'nullable|regex:/^[a-zA-Z0-9_\-\/]+$/',
        'server_pull_interval' => 'integer|between:1,86400',
        'server_push_interval' => 'integer|between:1,86400',
        'device_limit_mode' => 'integer',
        'server_ws_enable' => 'boolean',
        'server_ws_url' => 'nullable|url',
        // frontend
        'frontend_theme' => 'nullable|string|max:64|regex:/\A[A-Za-z0-9_-]+\z/',
        'frontend_theme_sidebar' => 'nullable|in:dark,light',
        'frontend_theme_header' => 'nullable|in:dark,light',
        'frontend_theme_color' => 'nullable|in:default,darkblue,black,green',
        'frontend_background_url' => 'nullable|url',
        // email
        'email_template' => 'sometimes|required|string|max:64|regex:/\A[A-Za-z0-9_-]+\z/',
        'email_host' => 'nullable|string|max:253|regex:/\A[A-Za-z0-9.:-]+\z/',
        'email_port' => 'nullable|integer|between:1,65535',
        'email_username' => 'nullable|string|max:254',
        'email_password' => 'nullable|string|max:4096',
        'email_encryption' => 'nullable|in:ssl,tls',
        'email_from_address' => 'nullable|email:strict|max:254',
        'remind_mail_enable' => 'boolean',
        // telegram
        'telegram_bot_enable' => 'boolean',
        'telegram_bot_token' => 'nullable|string|max:128|regex:/\A[0-9]+:[A-Za-z0-9_-]+\z/',
        'telegram_webhook_url' => 'nullable|url',
        'telegram_discuss_id' => 'nullable|string|max:512',
        'telegram_channel_id' => 'nullable|string|max:512',
        'telegram_discuss_link' => 'nullable|url',
        // app
        'windows_version' => 'nullable|string|max:512',
        'windows_download_url' => 'nullable|url:http,https|max:2048',
        'macos_version' => 'nullable|string|max:512',
        'macos_download_url' => 'nullable|url:http,https|max:2048',
        'android_version' => 'nullable|string|max:512',
        'android_download_url' => 'nullable|url:http,https|max:2048',
        // safe
        'email_whitelist_enable' => 'boolean',
        'email_whitelist_suffix' => 'nullable|array|max:100',
        'email_whitelist_suffix.*' => 'string|max:253',
        'email_gmail_limit_enable' => 'boolean',
        'captcha_enable' => 'nullable|in:0,1,2,3,true,false',
        'captcha_type' => 'in:recaptcha,turnstile,recaptcha-v3',
        'recaptcha_enable' => 'boolean',
        'recaptcha_key' => 'nullable|string|max:4096',
        'recaptcha_site_key' => 'nullable|string|max:512',
        'recaptcha_v3_secret_key' => 'nullable|string|max:4096',
        'recaptcha_v3_site_key' => 'nullable|string|max:512',
        'recaptcha_v3_score_threshold' => 'numeric|min:0|max:1',
        'turnstile_secret_key' => 'nullable|string|max:4096',
        'turnstile_site_key' => 'nullable|string|max:512',
        'email_verify' => 'bool',
        // 本地验证码设置
        'local_captcha_char_enable' => 'integer|in:0,1,2,3',
        'local_captcha_math_enable' => 'integer|in:0,1,2,3',
        'local_captcha_charset' => 'in:number,upper,lower,mixed',
        'local_captcha_length' => 'integer|in:4,5,6,0',
        // 密保卡设置
        'security_card_enable' => 'boolean',
        'safe_mode_enable' => 'boolean',
        'register_limit_by_ip_enable' => 'boolean',
        'register_limit_count' => 'integer',
        'register_limit_expire' => 'integer',
        'secure_path' => 'sometimes|required|string|min:8|max:80|regex:/\A[A-Za-z0-9_-]+\z/',
        'password_limit_enable' => 'boolean',
        'password_limit_count' => 'integer|between:1,1000',
        'password_limit_expire' => 'integer|between:1,10080',
        'default_remind_expire' => 'boolean',
        'default_remind_traffic' => 'boolean',
        'subscribe_template_singbox' => 'nullable|string|max:262144|json',
        'subscribe_template_clash' => 'nullable|string|max:262144',
        'subscribe_template_clashmeta' => 'nullable|string|max:262144',
        'subscribe_template_stash' => 'nullable|string|max:262144',
        'subscribe_template_surge' => 'nullable|string|max:262144',
        'subscribe_template_surfboard' => 'nullable|string|max:262144'
    ];
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    protected function prepareForValidation(): void
    {
        if (is_bool($this->input('captcha_enable'))) {
            $this->merge(['captcha_enable' => (int) $this->input('captcha_enable')]);
        }
    }

    public function rules()
    {
        return self::RULES;
    }

    public function messages()
    {
        // illiteracy prompt
        return [
            'app_url.url' => '站点URL格式不正确，必须携带http(s)://',
            'subscribe_url.url' => '订阅URL格式不正确，必须携带http(s)://',
            'server_token.min' => '通讯密钥长度必须大于16位',
            'server_api_prefix.regex' => '自定义API路径只能包含字母、数字、下划线、横线和斜杠',
            'tos_url.url' => '服务条款URL格式不正确，必须携带http(s)://',
            'telegram_webhook_url.url' => 'Telegram Webhook地址格式不正确，必须携带http(s)://',
            'telegram_discuss_link.url' => 'Telegram群组地址必须为URL格式，必须携带http(s)://',
            'logo.url' => 'LOGO URL格式不正确，必须携带https(s)://',
            'secure_path.min' => '后台路径长度最小为8位',
            'secure_path.regex' => '后台路径只能为字母或数字',
            'captcha_type.in' => '人机验证类型只能选择 recaptcha、turnstile 或 recaptcha-v3',
            'captcha_enable.in' => '第三方验证码启用范围只能选择 0(关闭)、1(前台)、2(后台)、3(前台+后台)',
            'local_captcha_char_enable.in' => '字符验证码启用范围只能选择 0-3',
            'local_captcha_math_enable.in' => '算术验证码启用范围只能选择 0-3',
            'local_captcha_charset.in' => '字符集只能选择 number、upper、lower 或 mixed',
            'local_captcha_length.in' => '验证码位数只能选择 4、5、6 或随机(0)',
            'recaptcha_v3_score_threshold.numeric' => 'reCAPTCHA v3 分数阈值必须为数字',
            'recaptcha_v3_score_threshold.min' => 'reCAPTCHA v3 分数阈值不能小于0',
            'recaptcha_v3_score_threshold.max' => 'reCAPTCHA v3 分数阈值不能大于1'
        ];
    }
}
