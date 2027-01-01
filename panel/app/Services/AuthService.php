<?php

namespace App\Services;

use App\Models\User;
use App\Services\Auth\WebCredentials;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    public function __construct(private User $user)
    {
    }

    public function generateAuthData(?string $ip = null, ?int $issuerSessionId = null): ?array
    {
        return DB::transaction(function () use ($ip, $issuerSessionId): ?array {
            $current = User::lockForUpdate()->findOrFail($this->user->id);
            abort_unless(WebCredentials::stillValid($current, $this->user), 403);

            if ($issuerSessionId !== null && !self::hasActiveSession($current, $issuerSessionId)) {
                return null;
            }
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

    private static function sessionExpired(PersonalAccessToken $session): bool
    {
        $now = now();
        $expiration = config('sanctum.expiration');
        return $session->expires_at?->lte($now)
            || ($expiration && $session->created_at->lte($now->subMinutes($expiration)));
    }

    // Call after locking the account, so logout and issuance have a definite order.
    public static function hasActiveSession(User $user, int $sessionId, bool $forPasswordChange = false): bool
    {
        $session = $user->tokens()->whereKey($sessionId)->lockForUpdate()->first(['id', 'abilities', 'created_at', 'expires_at']);
        return $session && !self::sessionExpired($session)
            && ($forPasswordChange || !WebCredentials::requiresPasswordChange($user, $session));
    }

    public function getSessions(): array
    {
        $now = now();
        return $this->user->tokens()
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->when(config('sanctum.expiration'), fn ($query, $minutes) => $query->where('created_at', '>', $now->copy()->subMinutes($minutes)))
            ->orderByDesc('id')
            ->get(['id', 'name', 'last_used_at', 'expires_at', 'created_at'])
            ->toArray();
    }

    public function removeSession(string $sessionId): bool
    {
        return DB::transaction(function () use ($sessionId): bool {
            $current = WebCredentials::lockSessionUser($this->user);
            return $current->tokens()->whereKey($sessionId)->delete() === 1;
        });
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
        if (!$accessToken || self::sessionExpired($accessToken)) {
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

        return $accessToken->tokenable->withAccessToken($accessToken);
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
