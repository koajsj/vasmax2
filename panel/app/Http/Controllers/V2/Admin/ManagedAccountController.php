<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Services\Auth\WebCredentials;
use App\Services\SubscriptionCatalog;
use App\Services\UserService;
use App\Services\VasmaX\AccountPolicy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ManagedAccountController extends Controller
{
    public function store(Request $request, UserService $users)
    {
        $request->merge(['username' => is_string($request->input('username'))
            ? strtolower($request->input('username')) : $request->input('username')]);

        $data = $request->validate(AccountPolicy::rules() + [
            'username' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9_.-]{2,63}$/D', Rule::unique('v2_user')],
            'email' => ['nullable', 'string', 'email:strict', 'max:64', Rule::unique('v2_user')],
            'password' => WebCredentials::passwordRules(),
            'force_password_change' => ['sometimes', 'boolean'],
            'plan_id' => ['nullable', 'integer', Rule::exists('v2_plan', 'id')->whereNull('archived_at')],
            'expired_at' => ['nullable', 'integer', 'min:1'],
            'transfer_enable' => ['sometimes', 'integer', 'between:0,9007199254740991'],
            'speed_limit' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'upload_mbps' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'download_mbps' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'device_limit' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'state' => ['sometimes', Rule::in(['active', 'suspended', 'banned'])],
        ]);

        try {
            $user = DB::transaction(function () use ($request, $data, $users): User {
                $user = $users->createUser($data + ['email' => null]);
                $user->username = $data['username'];
                $user->fill(array_intersect_key($data, array_flip([
                    'transfer_enable', 'expired_at', 'speed_limit', 'upload_mbps', 'download_mbps', 'device_limit', 'remarks',
                    'daily_quota_bytes', 'monthly_quota_bytes', 'connection_limit', 'allowed_protocols', 'allowed_node_ids',
                ])));
                $user->banned = ($data['state'] ?? '') === 'banned';
                $user->suspended_at = ($data['state'] ?? '') === 'suspended' ? time() : null;
                $user->must_change_password = (bool) ($data['force_password_change'] ?? true);
                $user->password_changed_at = time();
                $user->saveOrFail();
                WebCredentials::record($user, $request->user()->id, 'account_created', $request->ip());
                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->fail([409, '用户名或邮箱已被使用']);
        }

        return $this->success(['id' => $user->id, 'username' => $user->username, 'must_change_password' => $user->must_change_password]);
    }

    public function resetPassword(Request $request, WebCredentials $credentials)
    {
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'password' => WebCredentials::passwordRules(),
            'force_password_change' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($request, $data, $credentials): void {
            $target = User::lockForUpdate()->findOrFail($data['id']);
            Gate::forUser($request->user())->authorize('reset-managed-account-password', $target);
            $credentials->replace($target, $data['password'], !$target->is_admin && !$target->is_staff
                && (bool) ($data['force_password_change'] ?? true));
            WebCredentials::record($target, $request->user()->id, 'password_reset_by_admin', $request->ip());
        });

        return $this->success(['requires_login' => true]);
    }

    public function resetSubscription(Request $request)
    {
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'confirm' => ['required', 'accepted'],
        ]);

        DB::transaction(function () use ($data, $request): void {
            $user = User::lockForUpdate()->findOrFail($data['id']);
            abort_if($user->closed_at !== null || $user->is_admin || $user->is_staff, 403);
            $user->token = bin2hex(random_bytes(16));
            $user->subscription_updated_at = time();
            $user->saveOrFail();
            WebCredentials::record($user, $request->user()->id, 'subscription_token_rotated_by_admin', $request->ip());
        });

        return $this->success(true);
    }

    public function refreshSubscription(Request $request, SubscriptionCatalog $catalog)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $user = User::findOrFail($data['id']);
        $current = $catalog->forUser($user, $request);

        return $this->success([
            'status' => $current['status'],
            'node_count' => $current['node_count'],
        ])->header('Cache-Control', 'no-store');
    }

    public function state(Request $request, WebCredentials $credentials)
    {
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'state' => ['required', Rule::in(['active', 'suspended', 'banned', 'closed'])],
            'reason' => ['required_unless:state,active', 'nullable', 'string', 'max:512'],
        ]);

        $revoked = DB::transaction(function () use ($request, $data, $credentials): bool {
            $target = User::lockForUpdate()->findOrFail($data['id']);
            abort_if($target->is_admin || $target->is_staff, 403);
            abort_if($target->closed_at !== null && $data['state'] !== 'closed', 409);
            $target->banned = $data['state'] === 'banned';
            $target->suspended_at = $data['state'] === 'suspended' ? ($target->suspended_at ?? time()) : null;
            $target->closed_at = $data['state'] === 'closed' ? ($target->closed_at ?? time()) : null;
            $revokeProxy = $data['state'] === 'banned' || ($data['state'] === 'closed' && $target->isDirty());
            if ($revokeProxy) {
                $now = time();
                $target->token = bin2hex(random_bytes(16));
                $target->uuid = (string) Str::uuid();
                $target->subscription_updated_at = $now;
                VasmaXDevice::query()->where('user_id', $target->id)
                    ->whereNull('deleted_at')->whereNull('revoked_at')->update([
                        'credential_uuid' => null,
                        'credential_version' => DB::raw('credential_version + 1'),
                        'revoked_at' => $now,
                    ]);
            }
            if ($target->isDirty()) {
                $credentials->revoke($target);
                $action = $data['state'] === 'banned' ? 'account_banned_and_revoked' : 'account_' . $data['state'];
                WebCredentials::record($target, $request->user()->id, $action, $request->ip(), $data['reason'] ?? null);
            }
            return $revokeProxy;
        }, 3);

        // The node's next signed policy apply can withdraw old access; never claim immediate disconnection.
        return $this->success(['state' => $data['state'], 'credentials_revoked' => $revoked, 'node_sync_confirmed' => false]);
    }
}
