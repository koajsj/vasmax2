<?php

namespace App\Http\Controllers\V1\Passport;

use App\Services\Auth\SecurityCardGuard;
use App\Helpers\ResponseEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\AuthForget;
use App\Http\Requests\Passport\AuthLogin;
use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\Auth\MailLinkService;
use App\Services\AuthService;
use App\Services\CaptchaService;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function __construct(
        private readonly MailLinkService $mailLinkService,
        private readonly LoginService $loginService,
    ) {}

    /**
     * 通过邮件链接登录
     */
    public function loginWithMailLink(Request $request)
    {
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        $params = $request->validate([
            'email' => 'required|email:strict',
            'redirect' => 'nullable|string|max:120'
        ]);

        [$success, $result] = $this->mailLinkService->handleMailLink(
            $params['email'],
            $request->input('redirect')
        );

        if (!$success) {
            return $this->fail($result);
        }

        return $this->success($result);
    }

    /**
     * 用户登录
     */
    public function login(AuthLogin $request)
    {
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        [$success, $result] = $this->loginService->login(
            $request->input('username') ?? $request->input('email'),
            $request->input('password'),
            fn (string $scene): array => app(CaptchaService::class)->verify($request, $scene, 'login'),
            function (User $user) use ($request): bool {
                if (!$user->is_admin || !SecurityCardGuard::required()) {
                    return true;
                }
                $challengeId = $request->input('security_card_challenge_id');
                $answers = $request->input('security_card_answers', []);
                return $challengeId && $answers && SecurityCardGuard::verifyChallengeForUser($challengeId, $answers, $user->id);
            },
            $request->ip(),
        );
        if (!$success) {
            logger()->notice('Web login denied', ['ip' => $request->ip(), 'status' => $result[0]]);
            return $this->fail($result);
        }

        return $this->success($result)->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request)
    {
        $token = $request->bearerToken();
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        abort_unless(is_string($token) && $token !== '' && strlen($token) <= 255, 401, '未收到有效的登录凭据。');
        // An already absent token is an idempotent logout.
        $session = PersonalAccessToken::findToken($token);
        if ($session !== null) {
            abort_unless($session->delete(), 500, '服务端未确认会话撤销。');
        }
        return $this->success(true)->header('Cache-Control', 'no-store');
    }

    /**
     * 通过token登录
     */
    public function token2Login(Request $request)
    {
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        $data = $request->validate([
            'token' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/D'],
            'verify' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/D'],
            'redirect' => ['nullable', 'string', 'max:120'],
        ]);

        if (!empty($data['token'])) {
            return redirect()->to($this->mailLinkService->loginUrl($data['token'], $data['redirect'] ?? null))
                ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        }

        return $this->exchangeMailToken($data['verify'] ?? '', $request);
    }

    public function exchange(Request $request)
    {
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        $data = $request->validate(['verify' => ['required', 'string', 'alpha_num:ascii', 'max:64']]);
        return $this->exchangeMailToken($data['verify'], $request);
    }

    private function exchangeMailToken(string $verify, Request $request)
    {
        $data = $verify === '' ? null : $this->mailLinkService->exchange($verify, $request->ip());
        if (!$data) {
            return $this->fail([400, __('Token error')]);
        }

        return response()->json(['data' => $data])
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * 获取快速登录URL
     */
    public function getQuickLoginUrl(Request $request)
    {
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        $request->validate(['redirect' => 'nullable|string|max:120']);
        $authorization = $request->header('authorization') ?? $request->input('auth_data');

        if (!is_string($authorization) || $authorization === '') {
            return response()->json([
                'message' => ResponseEnum::CLIENT_HTTP_UNAUTHORIZED
            ], 401);
        }

        $user = AuthService::findUserByBearerToken($authorization);

        if (!$user) {
            return response()->json([
                'message' => ResponseEnum::CLIENT_HTTP_UNAUTHORIZED_EXPIRED
            ], 401);
        }

        $url = $this->mailLinkService->makeUrl($user, $request->input('redirect'));
        return $this->success($url)->header('Cache-Control', 'no-store');
    }

    /**
     * 忘记密码处理
     */
    public function forget(AuthForget $request)
    {
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        [$success, $result] = $this->loginService->resetPassword(
            $request->input('email'),
            $request->input('email_code'),
            $request->input('password'),
            $request->ip(),
        );

        if (!$success) {
            return $this->fail($result);
        }

        return $this->success(true);
    }
}
