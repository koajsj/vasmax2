<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Http\Controllers\V1\User\UserController;
use App\Services\Auth\WebCredentials;
use Closure;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

class User
{
    public function handle($request, Closure $next)
    {
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        $user = Auth::guard('sanctum')->user();
        $token = $user?->currentAccessToken();
        if (!$token instanceof PersonalAccessToken || !$user->allowsWebLogin()) {
            throw new ApiException('未登录或登陆已过期', 403);
        }

        $passwordOnly = WebCredentials::requiresPasswordChange($user, $token);
        if ($passwordOnly && !in_array($request->route()?->getActionName(), [
            UserController::class . '@changePassword',
            UserController::class . '@checkLogin',
        ], true)) {
            throw new ApiException('请先修改初始密码', 403);
        }
        $request->attributes->set('web.password_only', $passwordOnly);

        Auth::shouldUse('sanctum');

        return $next($request);
    }
}
