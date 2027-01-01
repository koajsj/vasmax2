<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConfigSave;
use App\Models\SubscribeTemplate;
use App\Models\Plan;
use App\Models\Setting;
use App\Services\MailService;
use App\Services\Auth\SecurityCardGuard;
use App\Services\Auth\WebCredentials;
use App\Services\TelegramService;
use App\Services\ThemeService;
use App\Services\TrafficResetService;
use App\Utils\Dict;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConfigController extends Controller
{


    public function getEmailTemplate()
    {
        $path = resource_path('views/mail/');
        $files = array_map(function ($item) use ($path) {
            return str_replace($path, '', $item);
        }, glob($path . '*'));
        return $this->success($files);
    }

    public function getThemeTemplate()
    {
        $path = public_path('theme/');
        $files = array_map(function ($item) use ($path) {
            return str_replace($path, '', $item);
        }, glob($path . '*'));
        return $this->success($files);
    }

    public function testSendMail(Request $request)
    {
        abort_if(blank($request->user()->email), 422, '当前管理员未设置邮箱。');
        $mailLog = MailService::sendEmail([
            'email' => $request->user()->email,
            'subject' => 'This is xboard test email',
            'template_name' => 'notify',
            'template_value' => [
                'name' => admin_setting('app_name', 'XBoard'),
                'content' => 'This is xboard test email',
                'url' => admin_setting('app_url')
            ]
        ]);
        abort_if($mailLog['error'] !== null, 502, '邮件发送失败，请核对 SMTP 配置。');
        return $this->success(true)->header('Cache-Control', 'no-store');
    }
    public function setTelegramWebhook(Request $request)
    {
        $hookUrl = $this->resolveTelegramWebhookUrl();
        if (blank($hookUrl)) {
            return $this->fail([422, 'Telegram Webhook地址未配置']);
        }
        $parsed = parse_url($hookUrl);
        abort_unless($parsed && strtolower($parsed['scheme'] ?? '') === 'https' && isset($parsed['host'])
            && !isset($parsed['user']) && !isset($parsed['pass']) && !isset($parsed['query']) && !isset($parsed['fragment']),
            422, 'Telegram Webhook 必须使用不含凭证和查询参数的 HTTPS 地址。');
        $token = (string) admin_setting('telegram_bot_token', '');
        abort_if($token === '', 422, '请先保存 Telegram 机器人密钥。');

        $telegramService = new TelegramService();
        $telegramService->getMe();
        $telegramService->setWebhook($hookUrl, TelegramService::webhookSecret($token));
        admin_setting(['telegram_webhook_header_auth' => true]);
        $telegramService->registerBotCommands();
        return $this->success(['success' => true])->header('Cache-Control', 'no-store');
    }

    public function fetch(Request $request)
    {
        $key = $request->input('key');
        $configMappings = $this->getConfigMappings();
        foreach ($configMappings as &$section) {
            foreach (Setting::SECRET_NAMES as $name) {
                if (array_key_exists($name, $section)) {
                    $section['_configured'][$name] = (string) $section[$name] !== '';
                    $section[$name] = null;
                }
            }
        }
        unset($section);
        return $this->success($key && isset($configMappings[$key]) ? [$key => $configMappings[$key]] : $configMappings)
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * 获取配置映射数据
     * 
     * @return array 配置映射数组
     */
    private function getConfigMappings(): array
    {
        return [
            'site' => [
                'logo' => admin_setting('logo'),
                'force_https' => (int) admin_setting('force_https', 0),
                'stop_register' => 1,
                'app_name' => admin_setting('app_name', 'XBoard'),
                'app_description' => admin_setting('app_description', 'XBoard is best!'),
                'app_url' => config('app.web_domain') ? config('app.url') : admin_setting('app_url'),
                'domain_configured' => (bool) config('app.web_domain'),
                'subscribe_url' => admin_setting('subscribe_url'),
                'tos_url' => admin_setting('tos_url'),
            ],
            'subscribe' => [
                'reset_traffic_method' => TrafficResetService::systemResetMethod(),
                'show_protocol_to_server_enable' => (bool) admin_setting('show_protocol_to_server_enable', 0),
                'default_remind_expire' => (bool) admin_setting('default_remind_expire', 1),
                'default_remind_traffic' => (bool) admin_setting('default_remind_traffic', 1),
                'subscribe_path' => admin_setting('subscribe_path', 's'),
            ],
            'frontend' => [
                'frontend_theme' => admin_setting('frontend_theme', 'Xboard'),
                'frontend_theme_sidebar' => admin_setting('frontend_theme_sidebar', 'light'),
                'frontend_theme_header' => admin_setting('frontend_theme_header', 'dark'),
                'frontend_theme_color' => admin_setting('frontend_theme_color', 'default'),
                'frontend_background_url' => admin_setting('frontend_background_url'),
            ],
            'server' => [
                'server_token' => admin_setting('server_token'),
                'server_pull_interval' => admin_setting('server_pull_interval', 60),
                'server_push_interval' => admin_setting('server_push_interval', 60),
                'device_limit_mode' => (int) admin_setting('device_limit_mode', 0),
                'server_ws_enable' => (bool) admin_setting('server_ws_enable', false),
                'server_ws_url' => admin_setting('server_ws_url', ''),
            ],
            'email' => [
                'email_template' => admin_setting('email_template', 'default'),
                'email_host' => admin_setting('email_host'),
                'email_port' => admin_setting('email_port'),
                'email_username' => admin_setting('email_username'),
                'email_password' => admin_setting('email_password'),
                'email_encryption' => admin_setting('email_encryption'),
                'email_from_address' => admin_setting('email_from_address'),
                'remind_mail_enable' => (bool) admin_setting('remind_mail_enable', false),
            ],
            'telegram' => [
                'telegram_bot_enable' => (bool) admin_setting('telegram_bot_enable', 0),
                'telegram_bot_token' => admin_setting('telegram_bot_token'),
                'telegram_webhook_url' => admin_setting('telegram_webhook_url'),
                'telegram_discuss_link' => admin_setting('telegram_discuss_link')
            ],
            'app' => [
                'windows_version' => admin_setting('windows_version', ''),
                'windows_download_url' => admin_setting('windows_download_url', ''),
                'macos_version' => admin_setting('macos_version', ''),
                'macos_download_url' => admin_setting('macos_download_url', ''),
                'android_version' => admin_setting('android_version', ''),
                'android_download_url' => admin_setting('android_download_url', '')
            ],
            'safe' => [
                'email_verify' => (bool) admin_setting('email_verify', 0),
                'safe_mode_enable' => (bool) admin_setting('safe_mode_enable', 0),
                'secure_path' => admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))),
                'email_whitelist_enable' => (bool) admin_setting('email_whitelist_enable', 0),
                'email_whitelist_suffix' => admin_setting('email_whitelist_suffix', Dict::EMAIL_WHITELIST_SUFFIX_DEFAULT),
                'email_gmail_limit_enable' => (bool) admin_setting('email_gmail_limit_enable', 0),
                'captcha_enable' => (int) admin_setting('captcha_enable', 0),
                'captcha_type' => admin_setting('captcha_type', 'recaptcha'),
                'recaptcha_key' => admin_setting('recaptcha_key', ''),
                'recaptcha_site_key' => admin_setting('recaptcha_site_key', ''),
                'recaptcha_v3_secret_key' => admin_setting('recaptcha_v3_secret_key', ''),
                'recaptcha_v3_site_key' => admin_setting('recaptcha_v3_site_key', ''),
                'recaptcha_v3_score_threshold' => admin_setting('recaptcha_v3_score_threshold', 0.5),
                'turnstile_secret_key' => admin_setting('turnstile_secret_key', ''),
                'turnstile_site_key' => admin_setting('turnstile_site_key', ''),
                'password_limit_enable' => (bool) admin_setting('password_limit_enable', 1),
                'password_limit_count' => admin_setting('password_limit_count', 5),
                'password_limit_expire' => admin_setting('password_limit_expire', 60),
                // 本地验证码
                'local_captcha_char_enable' => (int) admin_setting('local_captcha_char_enable', 0),
                'local_captcha_math_enable' => (int) admin_setting('local_captcha_math_enable', 0),
                'local_captcha_charset' => admin_setting('local_captcha_charset', 'mixed'),
                'local_captcha_length' => (int) admin_setting('local_captcha_length', 4),
                'security_card_enable' => SecurityCardGuard::required(),
                // 保持向后兼容
                'recaptcha_enable' => (bool) admin_setting('captcha_enable', 0)
            ],
            'subscribe_template' => [
                'subscribe_template_singbox' => $this->formatTemplateContent(
                    subscribe_template('singbox') ?? '',
                    'json'
                ),
                'subscribe_template_clash' => subscribe_template('clash') ?? '',
                'subscribe_template_clashmeta' => subscribe_template('clashmeta') ?? '',
                'subscribe_template_stash' => subscribe_template('stash') ?? '',
                'subscribe_template_surge' => subscribe_template('surge') ?? '',
                'subscribe_template_surfboard' => subscribe_template('surfboard') ?? ''
            ]
        ];
    }

    public function save(ConfigSave $request)
    {
        $data = $request->validated();
        abort_if(config('app.web_domain') && array_key_exists('app_url', $data), 422, '站点主地址由部署环境配置。');
        foreach (Setting::SECRET_NAMES as $name) {
            // Existing forms often resubmit a redacted or empty value.
            if (array_key_exists($name, $data) && blank($data[$name])) {
                unset($data[$name]);
            }
        }

        // Normalize boolean switch values to integers (frontend sends true/false for toggle switches)
        $boolToIntKeys = ['captcha_enable'];
        foreach ($boolToIntKeys as $bk) {
            if (array_key_exists($bk, $data)) {
                if ($data[$bk] === true || $data[$bk] === 'true') $data[$bk] = 1;
                elseif ($data[$bk] === false || $data[$bk] === 'false') $data[$bk] = 0;
                else $data[$bk] = (int) $data[$bk];
            }
        }

        if (array_key_exists('frontend_theme', $data)) {
            abort_unless(count($data) === 1, 422, '请单独保存主题，其他配置未写入。');
            $theme = $data['frontend_theme'];
            $service = app(ThemeService::class);
            abort_if($theme !== null && !is_file($service->getThemeViewPath($theme) ?? ''), 422, '主题或视图不存在。');
            try {
                $service->switch($theme);
                admin_setting(['frontend_theme' => $theme]);
            } catch (\Throwable $error) {
                logger()->warning('Theme save did not complete', ['exception' => $error::class]);
                abort(503, '主题切换未完整确认，资源或主题状态可能已变化，请重新读取。');
            }
            return $this->success(true);
        }

        $templateKeys = [
            'subscribe_template_singbox' => 'singbox',
            'subscribe_template_clash' => 'clash',
            'subscribe_template_clashmeta' => 'clashmeta',
            'subscribe_template_stash' => 'stash',
            'subscribe_template_surge' => 'surge',
            'subscribe_template_surfboard' => 'surfboard',
        ];

        $templateData = array_intersect_key($data, $templateKeys);
        foreach (['subscribe_template_clash', 'subscribe_template_clashmeta', 'subscribe_template_stash'] as $key) {
            if (!isset($templateData[$key]) || trim($templateData[$key]) === '') {
                continue;
            }
            try {
                $yaml = \Symfony\Component\Yaml\Yaml::parse($templateData[$key]);
            } catch (\Symfony\Component\Yaml\Exception\ParseException) {
                abort(422, '订阅模板包含无效的 YAML。');
            }
            abort_unless(is_array($yaml) && !array_is_list($yaml), 422, '订阅 YAML 模板需要顶层映射。');
        }
        $settings = array_diff_key($data, $templateKeys);
        $save = function () use ($request, $settings, $templateData, $templateKeys): void {
            DB::transaction(function () use ($request, $settings, $templateData, $templateKeys): void {
                if (array_key_exists('secure_path', $settings) || array_key_exists('subscribe_path', $settings)) {
                    $paths = Setting::query()->whereIn('name', ['secure_path', 'frontend_admin_path', 'subscribe_path'])
                        ->pluck('value', 'name');
                    $admin = $settings['secure_path'] ?? $paths->get('secure_path')
                        ?? $paths->get('frontend_admin_path') ?? config('v2board.frontend_admin_path');
                    $subscribe = $settings['subscribe_path'] ?? $paths->get('subscribe_path')
                        ?? config('v2board.subscribe_path', 's');
                    $reserved = ['account', 'admin', 'register', 'build', 'assets', 'theme', 'plugins', 'api', 'horizon'];
                    abort_if(strcasecmp((string) $admin, (string) $subscribe) === 0
                        || in_array(strtolower((string) $admin), $reserved, true)
                        || in_array(strtolower((string) $subscribe), $reserved, true), 422,
                        '管理路径和订阅路径必须独立且不能使用系统路由。');
                }
                $this->checkCaptchaSettings($settings);
                if (isset($settings['reset_traffic_method'])) {
                    $method = (int) $settings['reset_traffic_method'];
                    if ($method !== TrafficResetService::systemResetMethod()) {
                        $reset = app(TrafficResetService::class);
                        foreach (Plan::whereNull('reset_traffic_method')->lockForUpdate()->lazyById(100) as $plan) {
                            $reset->reschedulePlan($plan, $method);
                        }
                    }
                }
                WebCredentials::lockSessionUser($request->user());
                if (!empty($settings['security_card_enable'])) {
                    SecurityCardGuard::assertAllAdministratorsEnrolled();
                }
                foreach ($settings as $key => $value) {
                    Setting::createOrUpdate($key, $key === 'security_card_enable' ? (int) $value : $value);
                }
                foreach ($templateData as $key => $value) {
                    SubscribeTemplate::setContent($templateKeys[$key], $value, invalidateCache: false);
                }
            }, 3);

            $cacheFailed = false;
            if ($settings !== []) {
                try {
                    app(\App\Support\Setting::class)->flush();
                } catch (\Throwable $error) {
                    logger()->warning('Settings cache invalidation failed', ['exception' => $error::class]);
                    $cacheFailed = true;
                }
            }
            foreach (array_keys($templateData) as $key) {
                try {
                    SubscribeTemplate::flushCache($templateKeys[$key]);
                } catch (\Throwable $error) {
                    logger()->warning('Subscription template cache invalidation failed', ['exception' => $error::class]);
                    $cacheFailed = true;
                }
            }
            abort_if($cacheFailed, 503, '配置已写入数据库，缓存更新未确认，请稍后重新读取。');
        };
        // Serialize settings writes and the security-card enrollment guard.
        SecurityCardGuard::synchronized($save);

        return $this->success(true);
    }

    private function checkCaptchaSettings(array $settings): void
    {
        if (!empty($settings['local_captcha_char_enable']) || !empty($settings['local_captcha_math_enable'])) {
            abort_unless(function_exists('imagepng'), 422, '启用本地验证码前，请安装支持 PNG 的 PHP GD 扩展。');
        }

        $providers = [
            'recaptcha' => ['recaptcha_site_key', 'recaptcha_key'],
            'recaptcha-v3' => ['recaptcha_v3_site_key', 'recaptcha_v3_secret_key'],
            'turnstile' => ['turnstile_site_key', 'turnstile_secret_key'],
        ];
        $keys = ['captcha_enable', 'captcha_type', ...array_merge(...array_values($providers))];
        if (!array_intersect($keys, array_keys($settings))) {
            return;
        }

        // Check the merged values under the same settings lock, including hidden keys.
        $current = Setting::whereIn('name', $keys)->get()->keyBy('name');
        $value = static fn (string $key, mixed $default = null) => array_key_exists($key, $settings)
            ? $settings[$key] : ($current->get($key)?->value ?? config('v2board.' . $key, $default));
        if (!(int) $value('captcha_enable', 0)) {
            return;
        }
        $provider = $value('captcha_type', 'recaptcha');
        abort_unless(isset($providers[$provider]), 422, '请选择支持的验证码服务。');
        foreach ($providers[$provider] as $key) {
            abort_if(blank($value($key)), 422, '启用第三方验证码前，请填写对应的站点公钥和密钥。');
        }
    }

    /**
     * 格式化模板内容
     * 
     * @param mixed $content 模板内容
     * @param string $format 输出格式 (json|string)
     * @return string 格式化后的内容
     */
    private function formatTemplateContent(mixed $content, string $format = 'string'): string
    {
        return match ($format) {
            'json' => match (true) {
                    is_array($content) => json_encode(
                        value: $content,
                        flags: JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    ),

                    is_string($content) && str($content)->isJson() => rescue(
                        callback: fn() => json_encode(
                            value: json_decode($content, associative: true, flags: JSON_THROW_ON_ERROR),
                            flags: JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        ),
                        rescue: $content,
                        report: false
                    ),

                    default => str($content)->toString()
                },

            default => str($content)->toString()
        };
    }

    private function getTelegramWebhookBaseUrl(): ?string
    {
        $customUrl = trim((string) admin_setting('telegram_webhook_url', ''));
        if ($customUrl !== '') {
            return rtrim($customUrl, '/');
        }

        $appUrl = trim((string) admin_setting('app_url', ''));
        if ($appUrl !== '') {
            return rtrim($appUrl, '/');
        }

        return null;
    }

    private function resolveTelegramWebhookUrl(): ?string
    {
        $baseUrl = $this->getTelegramWebhookBaseUrl();
        if (!$baseUrl) {
            return null;
        }

        if (str_contains($baseUrl, '/api/v1/guest/telegram/webhook')) {
            return $baseUrl;
        }

        return $baseUrl . '/api/v1/guest/telegram/webhook';
    }
}
