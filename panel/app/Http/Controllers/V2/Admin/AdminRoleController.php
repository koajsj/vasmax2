<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\AdminAccess;
use App\Services\Auth\SecurityCardGuard;
use App\Services\Auth\WebCredentials;
use App\Services\VasmaX\InitialSetup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AdminRoleController extends Controller
{
    public function session(Request $request, InitialSetup $setup): JsonResponse
    {
        $user = $request->user();
        $full = AdminAccess::isFull($user);
        return $this->success([
            'id' => $user->id,
            'role' => $full ? 'full' : $user->administrator_role,
            'sections' => $full ? null : (AdminAccess::ROLES[$user->administrator_role] ?? []),
            'initial_setup_pending' => $full && $setup->isPending(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless(AdminAccess::isFull($request->user()), 403);
        $filters = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:64'],
            'page' => ['sometimes', 'integer', 'between:1,10000'],
        ]);

        $query = User::where('is_admin', true);
        if (!empty($filters['q'])) {
            $term = '%' . strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->where(fn ($rows) => $rows->whereRaw("username LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("email LIKE ? ESCAPE '!'", [$term]));
        }
        $page = $query->orderBy('id')->simplePaginate(20, [
            'id', 'username', 'email', 'administrator_role', 'last_login_at',
        ], 'page', (int) ($filters['page'] ?? 1));

        return $this->success([
            'items' => $page->items(),
            'has_more' => $page->hasMorePages(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, int $id, WebCredentials $credentials): JsonResponse
    {
        $actor = $request->user();
        abort_unless(AdminAccess::isFull($actor) && (int) $actor->id !== $id, 403);
        $data = $request->validate([
            'role' => ['present', 'nullable', Rule::in(array_keys(AdminAccess::ROLES))],
        ]);
        SecurityCardGuard::synchronized(fn () => DB::transaction(function () use ($id, $data, $actor, $request, $credentials): void {
            WebCredentials::lockSessionUser($actor);
            $target = User::lockForUpdate()->findOrFail($id);
            abort_if(AdminAccess::isFull($target) || $target->is_staff, 403);
            abort_if($data['role'] !== null && (!$target->allowsWebLogin() || $target->must_change_password), 422,
                '仅可为有效且已修改初始密码的账号分配权限。');
            abort_if($data['role'] !== null && SecurityCardGuard::required() && !SecurityCardGuard::hasCard($target->id), 422,
                '全局密保卡验证开启时，仅可授权已登记密保卡的账号。');
            $target->administrator_role = $data['role'];
            $target->is_admin = $data['role'] !== null;
            if ($target->isDirty()) {
                $credentials->revoke($target);
                WebCredentials::record($target, $actor->id, 'administrator_role_changed', $request->ip(), $data['role']);
            }
        }));
        return $this->success(true)->header('Cache-Control', 'no-store, private');
    }
}
