<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\UserChangePassword;
use App\Http\Requests\User\UserUpdate;
use App\Models\Plan;
use App\Models\User;
use App\Services\Auth\MailLinkService;
use App\Services\Auth\WebCredentials;
use App\Services\AuthService;
use App\Services\Plugin\HookManager;
use App\Services\SubscriptionCatalog;
use App\Services\UserService;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function getActiveSession(Request $request)
    {
        $user = $request->user();
        $authService = new AuthService($user);
        return $this->success($authService->getSessions())->header('Cache-Control', 'no-store, private');
    }

    public function removeActiveSession(Request $request)
    {
        $user = $request->user();
        $authService = new AuthService($user);
        $data = $request->validate(['session_id' => ['required', 'integer', 'min:1']]);
        return $this->success($authService->removeSession((string) $data['session_id']));
    }

    public function checkLogin(Request $request)
    {
        $data = [
            'is_login' => (bool) $request->user()?->id,
            'must_change_password' => (bool) $request->attributes->get('web.password_only'),
        ];
        if ($request->user()?->is_admin) {
            $data['is_admin'] = true;
        }
        return $this->success($data)->header('Cache-Control', 'no-store, private');
    }

    public function changePassword(UserChangePassword $request, WebCredentials $credentials)
    {
        if (!$credentials->change(
            $request->user(),
            $request->input('old_password'),
            $request->input('new_password'),
            $request->ip(),
        )) {
            return $this->fail([400, __('The old password is wrong or the new password matches the current password')]);
        }

        return $this->success(['requires_login' => true])->header('Cache-Control', 'no-store');
    }

    public function loginHistory(Request $request)
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000']]);
        return $this->success($request->user()->loginHistory((int) ($data['page'] ?? 1)))
            ->header('Cache-Control', 'no-store, private');
    }

    public function info(Request $request)
    {
        $user = User::where('id', $request->user()->id)
            ->select([
                'email',
                'username',
                'transfer_enable',
                'last_login_at',
                'created_at',
                'banned',
                'remind_expire',
                'remind_traffic',
                'expired_at',
                'plan_id',
                'telegram_id',
                'uuid'
            ])
            ->first();
        if (!$user) {
            return $this->fail([400, __('The user does not exist')]);
        }
        $user['avatar_url'] = $user->email ? 'https://cdn.v2ex.com/gravatar/' . md5($user->email) . '?s=64&d=identicon' : null;
        return $this->success($user);
    }

    public function getSubscribe(Request $request, SubscriptionCatalog $catalog)
    {
        $policyFields = ['id', 'group_id', 'banned', 'closed_at', 'suspended_at', 'daily_quota_bytes', 'monthly_quota_bytes'];
        $user = User::where('id', $request->user()->id)
            ->select([
                ...$policyFields,
                'plan_id',
                'token',
                'expired_at',
                'u',
                'd',
                'transfer_enable',
                'email',
                'uuid',
                'device_limit',
                'speed_limit',
                'next_reset_at'
            ])
            ->first();
        if (!$user) {
            return $this->fail([400, __('The user does not exist')]);
        }
        if ($user->plan_id) {
            $user['plan'] = Plan::find($user->plan_id);
            if (!$user['plan']) {
                return $this->fail([400, __('Subscription plan does not exist')]);
            }
        }
        $user->makeHidden($policyFields);
        $user['subscribe_url'] = $catalog->status($user) === 'active' ? $catalog->baseUrl($user) : null;
        if ($user['subscribe_url'] === null) {
            $user->token = null;
            $user->uuid = null;
        }
        $userService = new UserService();
        $user['reset_day'] = $userService->getResetDay($user);
        $user = HookManager::filter('user.subscribe.response', $user);
        return $this->success($user)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function resetSecurity()
    {
        return $this->fail([405, '请在账户中心确认当前密码后重置订阅链接。'])
            ->header('Cache-Control', 'no-store')->header('Allow', 'POST');
    }

    public function update(UserUpdate $request)
    {
        $updateData = $request->only([
            'remind_expire',
            'remind_traffic'
        ]);

        $user = $request->user();
        try {
            $user->update($updateData);
        } catch (\Exception $e) {
            return $this->fail([400, __('Save failed')]);
        }

        return $this->success(true);
    }

    public function getQuickLoginUrl(Request $request, MailLinkService $links)
    {
        $user = $request->user();

        $request->validate(['redirect' => 'nullable|string|max:120']);
        $url = $links->makeUrl($user, $request->input('redirect'));
        return $this->success($url)->header('Cache-Control', 'no-store');
    }
}
