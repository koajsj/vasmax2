<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class LoginService
{
    /**
     * @param callable(string): array $verifyCaptcha
     * @param callable(User): bool $verifySecondFactor
     */
    public function login(string $identifier, #[\SensitiveParameter] string $password, callable $verifyCaptcha, callable $verifySecondFactor): array
    {
        $identifier = trim($identifier);
        $user = str_contains($identifier, '@')
            ? User::where('email', $identifier)->first()
            : User::where('username', strtolower($identifier))->first();

        $key = 'web-login:' . ($user ? 'user:' . $user->id : hash('sha256', strtolower($identifier)));
        $limit = max(1, (int) admin_setting('password_limit_count', 5));
        $decay = max(60, (int) admin_setting('password_limit_expire', 60) * 60);
        $limited = (bool) admin_setting('password_limit_enable', true);

        if ($limited && RateLimiter::tooManyAttempts($key, $limit)) {
            return $this->loginThrottled($key);
        }

        [$captchaValid, $captchaError] = $verifyCaptcha($user?->is_admin ? 'admin' : 'frontend');
        if (!$captchaValid) {
            return [false, $captchaError];
        }

        if ($limited && !Cache::lock('reserve-attempt:' . $key, 5)->get(function () use ($key, $limit, $decay): bool {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                return false;
            }
            RateLimiter::hit($key, $decay);
            return true;
        })) {
            return $this->loginThrottled($key);
        }

        if (!$user || !WebCredentials::verifies($password, $user)) {
            return [false, [400, __('Incorrect account or password')]];
        }
        if (!$user->allowsWebLogin()) {
            $message = match (true) {
                $user->banned => '账号已被封禁。',
                $user->closed_at !== null => '账号已关闭。',
                $user->suspended_at !== null => '账号已停用。',
                default => '账号已到期。',
            };
            return [false, [403, $message]];
        }

        if (!$verifySecondFactor($user)) {
            return [false, [400, '登录验证失败']];
        }
        if ($limited) {
            RateLimiter::clear($key);
        }
        return [true, $user];
    }

    private function loginThrottled(string $key): array
    {
        return [false, [429, __('There are too many password errors, please try again after :minute minutes.', [
            'minute' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60)),
        ])]];
    }

    public function resetPassword(string $email, string $emailCode, #[\SensitiveParameter] string $password, ?string $ip = null): array
    {
        $user = User::where('email', $email)->first();
        if (!$user) {
            return [false, [400, __('Incorrect email verification code')]];
        }
        $email = $user->email;
        $limitKey = CacheKey::get('FORGET_REQUEST_LIMIT', $email);
        $codeKey = CacheKey::get('EMAIL_VERIFY_CODE', $email);
        $result = Cache::lock('password-recovery:' . $user->id, 30)->get(function () use ($user, $limitKey, $codeKey, $emailCode, $password, $ip): array {
            if (RateLimiter::tooManyAttempts($limitKey, 3)) {
                return [false, [429, __('Reset failed, Please try again later')]];
            }
            $code = Cache::get($codeKey);
            if (!is_array($code) || $code['user_id'] !== $user->id
                || $code['session_version'] !== $user->web_session_version || !hash_equals($code['code'], $emailCode)) {
                RateLimiter::hit($limitKey, 300);
                return [false, [400, __('Incorrect email verification code')]];
            }

            DB::transaction(function () use ($user, $password, $ip): void {
                $current = User::lockForUpdate()->findOrFail($user->id);
                abort_if($current->email !== $user->email || !$current->allowsWebLogin()
                    || $current->web_session_version !== $user->web_session_version, 403);
                app(WebCredentials::class)->replace($current, $password, false);
                WebCredentials::record($current, $current->id, 'password_reset_via_email', $ip);
            });
            Cache::forget($codeKey);
            RateLimiter::clear($limitKey);
            HookManager::call('user.password.reset.after', $user->refresh());
            return [true, true];
        });

        return $result ?: [false, [429, __('Reset failed, Please try again later')]];
    }

    public function generateQuickLoginUrl(User $user, ?string $redirect = null): ?string
    {
        return app(MailLinkService::class)->makeUrl($user, $redirect, 60);
    }
}
