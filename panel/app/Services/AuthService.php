<?php

namespace App\Services;

use App\Models\User;
use App\Services\Auth\WebCredentials;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    public function __construct(private User $user)
    {
    }

    public function generateAuthData(?string $ip = null): array
    {
        return DB::transaction(function () use ($ip): array {
            $current = User::lockForUpdate()->findOrFail($this->user->id);
            abort_unless($current->allowsWebLogin()
                && $current->web_session_version === $this->user->web_session_version
                && $current->is_admin === $this->user->is_admin
                && $current->is_staff === $this->user->is_staff
                && hash_equals($current->password, $this->user->password), 403);

            $setup = $current->must_change_password;
            $token = $current->createToken(
                Str::random(20),
                $setup ? ['password:change'] : ['*'],
                $setup ? now()->addMinutes(15) : now()->addYear()
            );
            [, $plainTextToken] = explode('|', $token->plainTextToken, 2);

            $current->last_login_at = time();
            $current->saveOrFail();
            WebCredentials::record($current, $current->id, 'login', $ip);

            return [
                'token' => $setup ? null : $current->token,
                'auth_data' => 'Bearer ' . $plainTextToken,
                'is_admin' => $current->is_admin,
                'must_change_password' => $setup,
            ];
        });
    }

    public function getSessions(): array
    {
        return $this->user->tokens()
            ->get(['id', 'name', 'last_used_at', 'expires_at', 'created_at'])
            ->toArray();
    }

    public function removeSession(string $sessionId): bool
    {
        $this->user->tokens()->where('id', $sessionId)->delete();
        return true;
    }

    public function removeAllSessions(): bool
    {
        $this->user->tokens()->delete();
        return true;
    }

    public static function resolveWebAccessToken(string $bearerToken): ?PersonalAccessToken
    {
        $token = preg_replace('/^Bearer /i', '', $bearerToken);
        if ($token === '' || strlen($token) > 255) {
            return null;
        }

        $accessToken = PersonalAccessToken::findToken($token);
        if (!$accessToken || $accessToken->expires_at?->isPast()) {
            return null;
        }
        $expiration = config('sanctum.expiration');
        if ($expiration && $accessToken->created_at->lte(now()->subMinutes($expiration))) {
            return null;
        }

        $user = $accessToken->tokenable;
        return $user instanceof User && $user->allowsWebLogin() ? $accessToken : null;
    }

    public static function findUserByBearerToken(string $bearerToken): ?User
    {
        $accessToken = self::resolveWebAccessToken($bearerToken);
        if (!$accessToken || WebCredentials::requiresPasswordChange($accessToken->tokenable, $accessToken)) {
            return null;
        }

        return $accessToken->tokenable;
    }

    public static function decryptAuthData(string $authorization): ?array
    {
        $user = self::findUserByBearerToken($authorization);
        if (!$user) {
            return null;
        }

        return [
            'id' => $user->id,
            'email' => $user->email,
            'is_admin' => (bool) $user->is_admin,
            'is_staff' => (bool) $user->is_staff,
        ];
    }
}
