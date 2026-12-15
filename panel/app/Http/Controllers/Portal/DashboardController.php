<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\V1\User\NoticeController;
use App\Http\Controllers\V1\User\UserController;
use App\Http\Controllers\V2\LocalCaptchaController;
use App\Http\Controllers\V2\VasmaXConnectionController;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Services\SubscriptionCatalog;
use App\Services\VasmaX\DeviceRegistry;
use App\Services\VasmaX\DeviceTelemetry;
use App\Services\VasmaX\FlowConnectionHistory;
use App\Services\VasmaX\FlowStatistics;
use App\Services\VasmaX\TrafficLedger;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class DashboardController extends Controller
{
    public function show(Request $request, SubscriptionCatalog $catalog)
    {
        if ($request->is('/') && config('app.web_admin_domain') && $request->getHost() === config('app.web_admin_domain')) {
            return redirect('/admin/')->header('Cache-Control', 'no-store');
        }
        abort_unless(is_file(public_path('build/manifest.json')), 503, 'Web 模块资源尚未安装。');
        abort_if(app()->environment('production') && Vite::isRunningHot(), 503, '生产环境无法使用开发资源。');

        $user = $request->user();
        if (!$user) {
            $adminLogin = $request->query('login') === 'admin';
            $captchaRequest = Request::create('/api/v2/captcha/bundle', 'GET', [
                'scene' => $adminLogin ? 'admin' : 'frontend',
            ]);
            $key = 'portal-captcha:' . $request->ip();
            $captcha = RateLimiter::attempt($key, 30,
                static fn () => app(LocalCaptchaController::class)->bundle($captchaRequest)->getData(true)['data']);
            if ($captcha === false) {
                throw new ThrottleRequestsException('验证码请求过多。', null, ['Retry-After' => RateLimiter::availableIn($key)]);
            }
            return response()->view('portal.login', [
                'adminLogin' => $adminLogin,
                'captcha' => $captcha,
                'captchaSiteKeys' => [
                    'turnstile' => admin_setting('turnstile_site_key', ''),
                    'recaptcha-v3' => admin_setting('recaptcha_v3_site_key', ''),
                    'recaptcha' => admin_setting('recaptcha_site_key', ''),
                ],
            ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }

        $passwordOnly = (bool) $request->attributes->get('web.password_only');
        $input = $passwordOnly ? [] : $request->validate([
            'section' => ['sometimes', Rule::in(['dashboard', 'subscription', 'devices', 'security', 'notices'])],
            'page' => ['sometimes', 'integer', 'between:1,10000'],
            'current' => ['sometimes', 'integer', 'between:1,10000'],
            'device' => ['nullable', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
        ]);
        $section = $passwordOnly ? 'security' : ($input['section'] ?? 'dashboard');
        $data = compact('user', 'section', 'passwordOnly');
        $page = (int) ($input['page'] ?? 1);

        if ($section === 'dashboard') {
            $periodTraffic = app(TrafficLedger::class)->summary($user);
            $data['dashboard'] = [
                'account' => ['username' => $user->username, 'email' => $user->email],
                'status' => $catalog->status($user, $periodTraffic), 'expired_at' => $user->expired_at,
                'used_bytes' => $user->getTotalUsedTraffic(), 'quota_bytes' => $user->transfer_enable,
                'remaining_bytes' => $user->getRemainingTraffic(),
                'registered_devices' => VasmaXDevice::where('user_id', $user->id)->whereNull('deleted_at')->count(),
                'last_login_at' => $user->last_login_at,
                'last_activity_at' => app(FlowConnectionHistory::class)->activity((int) $user->id)->max('last_observed_at'),
                'period_traffic' => $periodTraffic,
            ];
            $data['connectionSummary'] = app(VasmaXConnectionController::class)->ownSummary($request)->getData(true)['data'];
        } elseif ($section === 'subscription') {
            $selectedDevice = $input['device'] ?? '';
            try {
                $subscription = $catalog->forUser($user, $request);
            } catch (ModelNotFoundException $error) {
                if ($selectedDevice === '' || $error->getModel() !== VasmaXDevice::class) {
                    throw $error;
                }
                $selectedDevice = '';
                $subscription = ['status' => 'device_unavailable', 'formats' => [], 'groups' => []];
            }
            unset($subscription['subscribe_url']);
            foreach ($subscription['formats'] as &$format) unset($format['url']);
            unset($format);
            foreach ($subscription['groups'] as &$group) {
                foreach ($group['formats'] as &$format) unset($format['url']);
                unset($format);
            }
            unset($group);
            $data['catalog'] = $subscription;
            $data['devices'] = $this->devices($user, $page, includeTelemetry: false);
            $data['selectedDevice'] = $selectedDevice;
        } elseif ($section === 'devices') {
            $data['devices'] = $this->devices($user, $page, includeTelemetry: true);
            $traffic = app(FlowStatistics::class)->devices((int) $user->id, time(),
                deviceIds: array_column($data['devices']['items'], 'id'));
            $data['traffic'] = array_column($traffic['devices'], null, 'device_id');
            $data['trafficTimezone'] = $traffic['timezone'];
            $data['registrationKey'] = (string) Str::uuid();
        } elseif ($section === 'security') {
            $data['history'] = $passwordOnly ? ['items' => [], 'has_more' => false]
                : app(UserController::class)->loginHistory($request)->getData(true)['data'];
            $data['historyPage'] = $page;
        } else {
            $response = app(NoticeController::class)->fetch($request)->getData(true);
            $current = (int) ($input['current'] ?? 1);
            if (!$response['data'] && $current > 1) {
                $request->query->set('current', 1);
                $response = app(NoticeController::class)->fetch($request)->getData(true);
                $current = 1;
            }
            foreach ($response['data'] as &$notice) {
                $parts = parse_url($notice['img_url'] ?? '');
                $notice['image'] = is_array($parts) && !isset($parts['user']) && !isset($parts['pass'])
                    && isset($parts['host'], $parts['scheme'])
                    && ($parts['scheme'] === 'https' || ($parts['scheme'] === 'http' && !$request->isSecure()))
                    ? $notice['img_url'] : null;
                unset($notice['img_url']);
            }
            unset($notice);
            $data['notices'] = ['items' => $response['data'], 'page' => $current, 'has_more' => $current < $response['last_page']];
        }

        $view = $section === 'subscription' ? 'subscriptions' : $section;
        return response()->view('portal.' . $view, $data)->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function devices(User $user, int $page, bool $includeTelemetry): array
    {
        $registry = app(DeviceRegistry::class);
        $result = $registry->list($user, null, $page, 20);
        if (!$result->items() && $page > 1) {
            $result = $registry->list($user, null, 1, 20);
        }
        $items = $result->items();
        return [
            'items' => $includeTelemetry
                ? app(DeviceTelemetry::class)->forDevices($items, includePeer: true)
                : array_map(static fn (VasmaXDevice $device): array => $device->registryData(), $items),
            'page' => $result->currentPage(), 'has_more' => $result->hasMorePages(),
        ];
    }
}
