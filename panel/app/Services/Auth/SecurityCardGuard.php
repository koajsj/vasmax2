<?php

namespace App\Services\Auth;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SecurityCardGuard
{
    public const COLS = ['A','B','C','D','E','F','G','H','I','J','K','L'];
    public const ROWS = 12;

    public static function issueChallenge(): array
    {
        abort_unless(DB::table('v2_security_cards')->where('is_enabled', true)->exists(),
            503, '密保卡验证已启用但没有可用的卡，请联系管理员。');

        $count = random_int(3, 4);
        $positions = [];

        while (count($positions) < $count) {
            $col = self::COLS[random_int(0, count(self::COLS) - 1)];
            $row = random_int(1, self::ROWS);
            $key = $col . $row;
            if (!in_array($key, $positions, true)) {
                $positions[] = $key;
            }
        }

        $challengeId = Str::random(32);
        abort_unless(Cache::put('security_card_challenge:' . $challengeId, [
            'positions' => $positions,
        ], 300), 503, '密保卡挑战暂不可用。');

        return ['challenge_id' => $challengeId, 'positions' => $positions];
    }

    /**
     * 验证密保卡答案（支持两种格式）
     * @param int $userId 用户ID
     */
    public static function verifyChallengeForUser(string $challengeId, array $answers, int $userId): bool
    {
        // 验证 challengeId 格式
        if (!preg_match('/^[a-zA-Z0-9]{1,64}$/', $challengeId)) {
            return false;
        }

        // 限制 answers 数量（密保卡最多 4 个坐标）
        if (count($answers) > 6) {
            return false;
        }

        $challenge = WebCredentials::consumeChallenge('security_card_challenge:' . $challengeId);
        if (!is_array($challenge) || (isset($challenge['user_id']) && (int) $challenge['user_id'] !== $userId)) {
            return false;
        }

        $positions = $challenge['positions'] ?? [];
        if (count($positions) < 2 || count($positions) > 4 || count($answers) !== count($positions)) {
            return false;
        }

        $record = DB::table('v2_security_cards')
            ->where('user_id', $userId)
            ->where('is_enabled', true)
            ->value('card_data');

        if ($record === null) {
            return false;
        }

        $card = json_decode(decrypt($record), true);

        foreach ($positions as $i => $pos) {
            // 支持字符串格式 "A3" 和对象格式 {col:"A", row:3}
            if (is_string($pos)) {
                $col = substr($pos, 0, 1);
                $row = (int) substr($pos, 1);
            } else {
                $col = $pos['col'];
                $row = $pos['row'];
            }
            $expected = $card[$col][$row] ?? null;
            $input = trim($answers[$i] ?? '');

            if ($expected === null || strcasecmp($input, $expected) !== 0) {
                return false;
            }
        }

        return true;
    }

    public static function synchronized(callable $action): mixed
    {
        return Cache::store('redis')->lock('vasmax:security-card-policy', 60)->block(5, $action);
    }

    public static function required(): bool
    {
        return (bool) Setting::where('name', 'security_card_enable')->value('value');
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
