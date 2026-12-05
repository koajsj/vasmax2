<?php

namespace App\Services\Auth;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class SecurityCardGuard
{
    public static function synchronized(callable $action): mixed
    {
        return Cache::store('redis')->lock('vasmax:security-card-policy', 60)->block(5, $action);
    }

    public static function required(): bool
    {
        return (bool) Setting::where('name', 'security_card_enable')->first()?->value;
    }

    public static function hasCard(int $userId): bool
    {
        return DB::table('v2_security_cards')->where('user_id', $userId)->where('is_enabled', true)->exists();
    }

    public static function assertAllAdministratorsEnrolled(): void
    {
        $missing = User::where('is_admin', true)->whereNotExists(function ($query): void {
            $query->selectRaw('1')->from('v2_security_cards')
                ->whereColumn('v2_security_cards.user_id', 'v2_user.id')->where('v2_security_cards.is_enabled', true);
        })->exists();
        abort_if($missing, 422, '所有管理员须先登记密保卡，才能开启全局密保卡验证。');
    }
}
