<?php

namespace App\Services\Auth;

use App\Jobs\SendEmailJob;
use App\Models\User;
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
            $link = $this->issue($user, $code, $redirect, 300);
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

    public function makeUrl(User $user, ?string $redirect, int $ttl = 60): ?string
    {
        return self::eligible($user) ? $this->issue($user, Str::random(48), $redirect, $ttl) : null;
    }

    private static function eligible(User $user): bool
    {
        return $user->exists && !$user->is_admin && $user->allowsWebLogin() && !$user->must_change_password;
    }

    private function issue(User $user, #[\SensitiveParameter] string $code, ?string $redirect, int $ttl): string
    {
        abort_unless(Cache::put(CacheKey::get('TEMP_TOKEN', $code), [
            'user_id' => $user->id,
            'version' => (int) $user->web_session_version,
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

    public function handleTokenLogin(#[\SensitiveParameter] string $token): ?User
    {
        $key = CacheKey::get('TEMP_TOKEN', $token);
        $data = WebCredentials::consumeChallenge($key);
        $id = is_array($data) ? ($data['user_id'] ?? null) : $data;
        $version = is_array($data) ? ($data['version'] ?? null) : 0;
        $user = $id ? User::find($id) : null;

        return $user && self::eligible($user) && $user->web_session_version === $version ? $user : null;
    }
}
