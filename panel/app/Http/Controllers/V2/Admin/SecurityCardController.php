<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\SecurityCardGuard;
use App\Services\Auth\WebCredentials;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 密保卡管理
 * 12×12 网格，列 A-L，行 1-12
 * 每格 2-3 位 "数字+字母" 组合
 */
class SecurityCardController extends Controller
{
    public function publicChallenge(): JsonResponse
    {
        $challenge = SecurityCardGuard::required() ? SecurityCardGuard::issueChallenge() : null;
        return response()->json(['data' => $challenge])->header('Cache-Control', 'no-store');
    }

    /**
     * 生成新密保卡
     * POST /api/v2/{secure_path}/admin/security-card/generate
     */
    public function generate(Request $request): JsonResponse
    {
        $card = $this->withConfirmedAdmin($request, function (User $user): array {
            $card = $this->generateCard();
            DB::table('v2_security_cards')->updateOrInsert(
                ['user_id' => $user->id],
                [
                    'card_data' => encrypt(json_encode($card)),
                    'is_enabled' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
            return $card;
        });

        return response()->json([
            'data' => [
                'card' => $card,
                'cols' => SecurityCardGuard::COLS,
                'rows' => range(1, SecurityCardGuard::ROWS),
                'message' => '请立即保存密保卡，并妥善保管。',
            ]
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * 获取密保卡状态（是否已启用）
     * GET /api/v2/{secure_path}/admin/security-card/status
     */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $record = DB::table('v2_security_cards')
            ->where('user_id', $user->id)
            ->first(['is_enabled', 'created_at']);

        return response()->json([
            'data' => [
                'enabled' => $record && $record->is_enabled,
                'required' => SecurityCardGuard::required(),
                'created_at' => $record?->created_at,
            ]
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * 查看密保卡（需要已登录）
     * POST /api/v2/{secure_path}/security-card/view
     */
    public function view(Request $request): JsonResponse
    {
        $record = $this->withConfirmedAdmin($request, fn (User $user) => DB::table('v2_security_cards')
            ->where('user_id', $user->id)
            ->where('is_enabled', true)
            ->first(['card_data', 'created_at']));

        if (!$record) {
            return response()->json(['message' => '未找到已启用的密保卡'], 404)->header('Cache-Control', 'no-store');
        }

        $card = json_decode(decrypt($record->card_data), true);

        return response()->json([
            'data' => [
                'card' => $card,
                'cols' => SecurityCardGuard::COLS,
                'rows' => range(1, SecurityCardGuard::ROWS),
                'created_at' => $record->created_at,
            ]
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * 禁用密保卡
     * POST /api/v2/{secure_path}/admin/security-card/disable
     */
    public function disable(Request $request): JsonResponse
    {
        $this->withConfirmedAdmin($request, function (User $user): void {
            abort_if(SecurityCardGuard::required(), 409, '全局密保卡验证开启时不能停用密保卡。');
            DB::table('v2_security_cards')
                ->where('user_id', $user->id)
                ->update(['is_enabled' => false, 'updated_at' => now()]);
        });

        return response()->json(['data' => true]);
    }

    private function withConfirmedAdmin(Request $request, Closure $action): mixed
    {
        $data = $request->validate(['current_password' => ['required', 'string', 'max:1024']]);
        $actor = $request->user();
        abort_unless(WebCredentials::verifies($data['current_password'], $actor), 422, '当前密码错误。');

        // Hash verification is expensive. Recheck its binding after waiting for the policy lock.
        return SecurityCardGuard::synchronized(fn () => DB::transaction(function () use ($actor, $action) {
            return $action(WebCredentials::lockSessionUser($actor));
        }, 3));
    }

    // Keep a clear response for old clients. Only the normal login flow issues tokens.
    public function verifyLogin(): JsonResponse
    {
        return response()->json(['message' => '请在登录时一并提交密保卡答案。'], 410)
            ->header('Cache-Control', 'no-store');
    }

    /**
     * 生成 12×12 密保卡数据
     */
    private function generateCard(): array
    {
        $card = [];
        $chars = '0123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz';

        foreach (SecurityCardGuard::COLS as $col) {
            $card[$col] = [];
            for ($row = 1; $row <= SecurityCardGuard::ROWS; $row++) {
                $len = random_int(2, 3);
                $val = '';
                for ($k = 0; $k < $len; $k++) {
                    $val .= $chars[random_int(0, strlen($chars) - 1)];
                }
                $card[$col][$row] = $val;
            }
        }

        return $card;
    }
}
