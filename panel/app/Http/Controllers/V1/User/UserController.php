<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\UserChangePassword;
use App\Http\Requests\User\UserTransfer;
use App\Http\Requests\User\UserUpdate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\Auth\WebCredentials;
use App\Services\AuthService;
use App\Services\Plugin\HookManager;
use App\Services\UserService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    protected $loginService;

    public function __construct(
        LoginService $loginService
    ) {
        $this->loginService = $loginService;
    }

    public function getActiveSession(Request $request)
    {
        $user = $request->user();
        $authService = new AuthService($user);
        return $this->success($authService->getSessions());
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
        $page = DB::table('v2_account_security_event')
            ->where('user_id', $request->user()->id)
            ->whereIn('action', ['login', 'password_changed', 'password_reset_by_admin', 'password_reset_via_email'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->simplePaginate(20, ['id', 'action', 'ip', 'created_at'], 'page', (int) ($data['page'] ?? 1));

        return $this->success([
            'items' => $page->items(),
            'has_more' => $page->hasMorePages(),
        ])->header('Cache-Control', 'no-store, private');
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
                'balance',
                'commission_balance',
                'plan_id',
                'discount',
                'commission_rate',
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

    public function getStat(Request $request)
    {
        $stat = [
            Order::where('status', 0)
                ->where('user_id', $request->user()->id)
                ->count(),
            Ticket::where('status', 0)
                ->where('user_id', $request->user()->id)
                ->count(),
            User::where('invite_user_id', $request->user()->id)
                ->count()
        ];
        return $this->success($stat);
    }

    public function getSubscribe(Request $request)
    {
        $user = User::where('id', $request->user()->id)
            ->select([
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
        $user['subscribe_url'] = Helper::getSubscribeUrl($user['token']);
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

    public function transfer(UserTransfer $request)
    {
        $amount = $request->input('transfer_amount');
        try {
            DB::transaction(function () use ($request, $amount) {
                $user = User::lockForUpdate()->find($request->user()->id);
                if (!$user) {
                    throw new \Exception(__('The user does not exist'));
                }
                if ($amount > $user->commission_balance) {
                    throw new \Exception(__('Insufficient commission balance'));
                }
                $user->commission_balance -= $amount;
                $user->balance += $amount;
                if (!$user->save()) {
                    throw new \Exception(__('Transfer failed'));
                }
            });
        } catch (\Exception $e) {
            return $this->fail([400, $e->getMessage()]);
        }
        return $this->success(true);
    }

    public function getQuickLoginUrl(Request $request)
    {
        $user = $request->user();

        $request->validate(['redirect' => 'nullable|string|max:120']);
        $url = $this->loginService->generateQuickLoginUrl($user, $request->input('redirect'));
        return $this->success($url)->header('Cache-Control', 'no-store');
    }
}
