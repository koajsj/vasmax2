<?php

namespace App\Services\Auth;

use App\Models\Plan;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AccountInvitations
{
    private const TABLE = 'v2_vasmax_account_invitations';

    public function __construct(private readonly UserService $users)
    {
    }

    public function issue(int $adminId, ?int $planId): array
    {
        $code = bin2hex(random_bytes(24));
        $now = time();
        $expiresAt = $now + 86400;
        $id = DB::table(self::TABLE)->insertGetId([
            'code_hash' => hash('sha256', $code),
            'admin_id' => $adminId,
            'plan_id' => $planId,
            'created_at' => $now,
            'expires_at' => $expiresAt,
        ]);
        return ['id' => $id, 'code' => $code, 'expires_at' => $expiresAt];
    }

    public function page(int $page): array
    {
        $now = time();
        $items = DB::table(self::TABLE . ' as invitations')
            ->leftJoin('v2_plan as plan', 'plan.id', '=', 'invitations.plan_id')
            ->orderByDesc('invitations.id')
            ->simplePaginate(20, [
                'invitations.id', 'invitations.plan_id', 'plan.name as plan_name',
                'plan.archived_at as plan_archived_at',
                'invitations.user_id', 'invitations.created_at', 'invitations.expires_at',
                'invitations.consumed_at', 'invitations.revoked_at',
            ], 'page', $page);
        return [
            'items' => $items->getCollection()->map(static function (object $item) use ($now): array {
                $status = match (true) {
                    $item->consumed_at !== null => 'used',
                    $item->revoked_at !== null => 'revoked',
                    (int) $item->expires_at <= $now => 'expired',
                    $item->plan_id !== null && ($item->plan_name === null || $item->plan_archived_at !== null) => 'plan_unavailable',
                    default => 'available',
                };
                unset($item->plan_archived_at);
                return (array) $item + ['status' => $status];
            })->all(),
            'page' => $page,
            'has_more' => $items->hasMorePages(),
        ];
    }

    public function revoke(int $id): bool
    {
        $now = time();
        return $this->available(DB::table(self::TABLE)->where('id', $id), $now)
            ->update(['revoked_at' => $now]) === 1;
    }

    public function redeem(
        #[\SensitiveParameter] string $code,
        string $username,
        #[\SensitiveParameter] string $password,
        ?string $ip,
    ): ?User {
        return DB::transaction(function () use ($code, $username, $password, $ip): ?User {
            $query = DB::table(self::TABLE)->where('code_hash', hash('sha256', $code));
            $invite = $this->available(clone $query, time())->lockForUpdate()->first();
            if (!$invite) {
                return null;
            }

            $planId = $invite->plan_id === null ? null : (int) $invite->plan_id;
            if ($planId !== null && !Plan::whereNull('archived_at')->lockForUpdate()->find($planId)) {
                return null;
            }

            // Claim before creating the account. A concurrent claim or revoke can only win once.
            $now = time();
            if ($this->available($query, $now)->update(['consumed_at' => $now]) !== 1) {
                return null;
            }
            $user = $this->users->createUser(['password' => $password, 'plan_id' => $planId]);
            $user->username = $username;
            $user->password_changed_at = $now;
            $user->saveOrFail();
            DB::table(self::TABLE)->where('id', $invite->id)->update(['user_id' => $user->id]);
            WebCredentials::record($user, null, 'account_registered_by_invitation', $ip);

            return $user;
        }, 3);
    }

    private function available(Builder $query, int $now): Builder
    {
        return $query->whereNull('consumed_at')->whereNull('revoked_at')->where('expires_at', '>', $now);
    }
}
