<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\V1\Passport\AuthController;
use App\Http\Controllers\V1\User\UserController;
use App\Http\Middleware\PortalSession;
use App\Http\Requests\Passport\AuthLogin;
use App\Http\Requests\User\UserChangePassword;
use App\Services\Auth\WebCredentials;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

final class SessionController
{
    public function login(Request $request, AuthController $controller): RedirectResponse
    {
        $identifier = trim($request->validate(['identifier' => ['required', 'string', 'max:64']])['identifier']);
        $request->merge(str_contains($identifier, '@') ? ['email' => $identifier, 'username' => null] : ['username' => $identifier, 'email' => null]);
        $form = $this->validatedRequest($request, AuthLogin::class);
        return $this->acceptAuthentication(
            $request, $controller->login($form), adminLogin: $request->query('login') === 'admin'
        );
    }

    public function exchange(Request $request, AuthController $controller): RedirectResponse
    {
        $destination = $request->input('redirect');
        $section = is_string($destination) ? ltrim($destination, '/') : '';
        $section = in_array($section, ['subscription', 'devices', 'security', 'notices'], true) ? $section : null;
        return $this->acceptAuthentication($request, $controller->exchange($request), $section);
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->deleteToken($request);
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('portal.account', $request->query('login') === 'admin' ? ['login' => 'admin'] : []);
    }

    public function password(Request $request, UserController $controller, WebCredentials $credentials): RedirectResponse
    {
        abort_unless($request->user(), 403);
        $form = $this->validatedRequest($request, UserChangePassword::class);
        $result = $controller->changePassword($form, $credentials);
        if (!$result->isSuccessful()) {
            return redirect()->route('portal.account', ['section' => 'security'])
                ->withErrors(['portal' => $result->getData(true)['message'] ?? '密码修改失败，请重试。']);
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($request->user()->is_admin) {
            return redirect()->route('portal.account', ['login' => 'admin'])
                ->with('status', '密码已修改，请用新密码登录管理后台。');
        }
        return redirect()->route('portal.account')->with('status', '密码已修改，请重新登录。');
    }

    private function acceptAuthentication(
        Request $request, JsonResponse $response, ?string $section = null, bool $adminLogin = false
    ): RedirectResponse {
        if (!$response->isSuccessful()) {
            $data = $response->getData(true);
            return redirect()->route('portal.account', $adminLogin ? ['login' => 'admin'] : [])
                ->withErrors(['portal' => $data['message'] ?? '操作失败，请重试。']);
        }
        $data = $response->getData(true);
        $authorization = $data['data']['auth_data'] ?? null;
        abort_unless(is_string($authorization) && str_starts_with($authorization, 'Bearer '), 500);
        $this->deleteToken($request);
        $request->session()->regenerate(true);
        $request->session()->put(PortalSession::TOKEN_KEY, $authorization);
        if ($adminLogin) {
            return redirect()->route('portal.account', ['login' => 'admin']);
        }
        return redirect()->route('portal.account', $section === null ? [] : ['section' => $section]);
    }

    private function deleteToken(Request $request): void
    {
        $authorization = $request->session()->get(PortalSession::TOKEN_KEY);
        if (is_string($authorization) && str_starts_with($authorization, 'Bearer ')) {
            PersonalAccessToken::findToken(substr($authorization, 7))?->delete();
        }
    }

    private function validatedRequest(Request $request, string $class): FormRequest
    {
        $form = $class::createFrom($request);
        $form->setContainer(app())->setRedirector(app('redirect'));
        $form->setUserResolver($request->getUserResolver());
        $form->setRouteResolver($request->getRouteResolver());
        $form->validateResolved();
        return $form;
    }
}
