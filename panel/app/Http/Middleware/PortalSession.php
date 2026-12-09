<?php

namespace App\Http\Middleware;

use App\Http\Controllers\VasmaXWebController;
use App\Services\Auth\WebCredentials;
use App\Services\AuthService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

final class PortalSession
{
    public const TOKEN_KEY = 'portal.auth_data';

    public function handle(Request $request, Closure $next): Response
    {
        abort_if(config('session.driver') === 'cookie', 500, 'Portal requires server-side session storage.');
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        if (!config('app.web_domain') && ($site = admin_setting('app_url')) && admin_setting('safe_mode_enable', 0)) {
            abort_unless($request->getHost() === parse_url($site, PHP_URL_HOST), 403);
        }

        // Portal authentication is exclusively from its server-side session.
        $request->headers->remove('Authorization');
        $authorization = $request->session()->get(self::TOKEN_KEY);
        $token = is_string($authorization) ? AuthService::resolveWebAccessToken($authorization) : null;
        $user = $token?->tokenable;
        if ($user) {
            $user->withAccessToken($token);
        } else {
            $request->session()->forget(self::TOKEN_KEY);
        }
        $request->setUserResolver(static fn () => $user);
        $passwordOnly = $user && WebCredentials::requiresPasswordChange($user, $token);
        $request->attributes->set('web.password_only', (bool) $passwordOnly);
        $nonce = Vite::useCspNonce();
        if (!$user && !$request->routeIs('portal.home', 'portal.account', 'portal.login', 'portal.exchange', 'portal.register', 'portal.register.store')) {
            $response = $request->expectsJson()
                ? response()->json(['message' => '请重新登录。'], 401)
                : redirect()->route('portal.account')->withErrors(['portal' => '登录已过期，请重新登录。']);
        } elseif ($passwordOnly && !$request->routeIs('portal.home', 'portal.account', 'portal.password', 'portal.logout')) {
            $response = $request->expectsJson()
                ? response()->json(['message' => '请先修改初始密码。'], 403)
                : redirect()->route('portal.account', ['section' => 'security']);
        } else {
            $response = $next($request);
        }
        $response->headers->set('Content-Security-Policy', VasmaXWebController::contentSecurityPolicy($nonce, allowNoticeImages: true));
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $response;
    }
}
