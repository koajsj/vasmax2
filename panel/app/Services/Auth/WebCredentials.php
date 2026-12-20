<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;

class WebCredentials
{
    // A failed delete must never grant access. Keep the lock through consumption.
    public static function consumeChallenge(#[\SensitiveParameter] string $key): mixed
    {
        return Cache::lock('consume:' . $key, 15)->get(static function () use ($key) {
            $value = Cache::get($key);
            return $value !== null && Cache::forget($key) ? $value : null;
        });
    }

    public static function passwordRules(): array
    {
        return ['required', 'string', 'max:128', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()->symbols()];
    }

    public static function verifies(#[\SensitiveParameter] string $password, User $user): bool
    {
        return Helper::multiPasswordVerify($user->password_algo, $user->password_salt, $password, $user->password);
    }

    public static function requiresPasswordChange(User $user, PersonalAccessToken $token): bool
    {
        return $user->must_change_password || in_array('password:change', $token->abilities ?? [], true);
    }

    public function change(User $user, #[\SensitiveParameter] string $oldPassword, #[\SensitiveParameter] string $newPassword, ?string $ip): bool
    {
        return DB::transaction(function () use ($user, $oldPassword, $newPassword, $ip): bool {
            $current = User::lockForUpdate()->findOrFail($user->id);
            if (!$current->allowsWebLogin() || $current->web_session_version !== $user->web_session_version
                || !self::verifies($oldPassword, $current) || self::verifies($newPassword, $current)) {
                return false;
            }

            $this->replace($current, $newPassword, false);
            self::record($current, $current->id, 'password_changed', $ip);
            return true;
        });
    }

    // Call inside the same transaction as the row lock and security event.
    public function replace(User $user, #[\SensitiveParameter] string $password, bool $forceChange): void
    {
        $user->password = Hash::driver('argon2id')->make($password);
        $user->password_algo = null;
        $user->password_salt = null;
        $user->password_changed_at = time();
        $user->must_change_password = $forceChange;
        $this->revoke($user);
    }

    public function revoke(User $user): void
    {
        $user->web_session_version = (int) $user->web_session_version + 1;
        $user->saveOrFail();
        $user->tokens()->delete();
    }

    public static function record(User $user, ?int $actor, string $action, ?string $ip, ?string $reason = null): void
    {
        DB::table('v2_account_security_event')->insert([
            'user_id' => $user->id,
            'actor_id' => $actor,
            'action' => $action,
            'reason' => $reason,
            'ip' => $ip,
            'created_at' => time(),
        ]);
    }
}
