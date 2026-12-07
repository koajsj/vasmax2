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
        $link = null;
        if ($user && Cache::add(CacheKey::get('LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP', $user->email), time(), 60)) {
            $link = $this->makeUrl($user, $redirect, 300);
        }

        if ($link !== null) {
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
        }

        return [true, true];
    }

    public function makeUrl(User $user, ?string $redirect, int $ttl): ?string
    {
        if (!$user->exists || $user->is_admin || !$user->allowsWebLogin() || $user->must_change_password) {
            return null;
        }

        $code = Str::random(48);
        if (!Cache::put(CacheKey::get('TEMP_TOKEN', $code), [
            'user_id' => $user->id,
            'version' => (int) $user->web_session_version,
        ], $ttl)) {
            return null;
        }

        return $this->loginUrl($code, $redirect);
    }

    public function loginUrl(string $code, ?string $redirect): string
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

    public function handleTokenLogin(string $token): ?User
    {
        $key = CacheKey::get('TEMP_TOKEN', $token);
        return Cache::lock('exchange-' . $key, 15)->get(function () use ($key): ?User {
            $data = Cache::pull($key);
            $id = is_array($data) ? ($data['user_id'] ?? null) : $data;
            $version = is_array($data) ? ($data['version'] ?? null) : 0;
            $user = $id ? User::find($id) : null;

            return $user && !$user->is_admin && $user->allowsWebLogin() && !$user->must_change_password
                && $user->web_session_version === $version ? $user : null;
        }) ?: null;
    }
}
