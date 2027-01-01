<?php

namespace App\Services\Auth;

use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Services\AuthService;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MailLinkService
{
    public function handleMailLink(string $email, ?string $redirect = null): array
    {
        if (!(int) admin_setting('login_with_mail_link_enable')) {
            return [false, [404, null]];
        }

        $user = User::where('email', $email)->first();
        if (!$user || !self::eligible($user)) {
            return [true, true];
        }

        $cooldown = Cache::lock(CacheKey::get('LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP', $user->email), 60);
        if (!$cooldown->get()) {
            return [true, true];
        }

        $code = Str::random(48);
        try {
            $link = $this->issue($user, $code, $redirect, 300, null);
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => __('Login to :name', ['name' => admin_setting('app_name', 'XBoard')]),
                'template_name' => 'mailLogin',
                'template_value' => [
                    'name' => admin_setting('app_name', 'XBoard'),
                    'link' => $link,
                    'url' => admin_setting('app_url'),
                ],
            ]);
        } catch (\Throwable $error) {
            Cache::forget(CacheKey::get('TEMP_TOKEN', $code));
            $cooldown->release();
            throw $error;
        }

        return [true, true];
    }

    public function makeUrl(User $user, ?string $redirect, int $ttl = 60): string
    {
        $session = $user->currentAccessToken();
        abort_unless(self::eligible($user) && $session, 403, '此账号不能使用快捷登录。');
        return $this->issue($user, Str::random(48), $redirect, $ttl, $session->getKey());
    }

    private static function eligible(User $user): bool
    {
        return $user->exists && !$user->is_admin && $user->allowsWebLogin() && !$user->must_change_password;
    }

    private function issue(User $user, #[\SensitiveParameter] string $code, ?string $redirect, int $ttl, ?int $issuerSessionId): string
    {
        abort_unless(Cache::put(CacheKey::get('TEMP_TOKEN', $code), [
            'user_id' => $user->id,
            'version' => (int) $user->web_session_version,
            'issuer_session_id' => $issuerSessionId,
        ], $ttl), 503, '登录链接暂不可用。');

        return $this->loginUrl($code, $redirect);
    }

    public function loginUrl(#[\SensitiveParameter] string $code, ?string $redirect): string
    {
        $path = '/account#verify=' . rawurlencode($code) . '&redirect=' . rawurlencode($this->safeRedirect($redirect));
        $baseUrl = admin_setting('app_url');
        return $baseUrl ? rtrim($baseUrl, '/') . $path : url($path);
    }

    private function safeRedirect(?string $redirect): string
    {
        // The portal takes a relative hash-router path.
        return $redirect && preg_match('~^/?[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$~D', $redirect)
            ? $redirect : 'dashboard';
    }

    public function exchange(#[\SensitiveParameter] string $token, ?string $ip): ?array
    {
        $key = CacheKey::get('TEMP_TOKEN', $token);
        $data = WebCredentials::consumeChallenge($key);
        // Older tickets do not distinguish emailed links from session-issued links.
        if (!is_array($data) || !array_key_exists('issuer_session_id', $data)) {
            return null;
        }
        $issuer = $data['issuer_session_id'];
        if ($issuer === null && !(int) admin_setting('login_with_mail_link_enable')) {
            return null;
        }
        $user = User::find($data['user_id']);
        if (!$user || !self::eligible($user) || $user->web_session_version !== $data['version']) {
            return null;
        }

        return (new AuthService($user))->generateAuthData($ip, $issuer);
    }
}
