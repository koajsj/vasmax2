<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Http\Controllers\V1\User\UserController;
use Closure;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

class User
{
    public function handle($request, Closure $next)
    {
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        $user = Auth::guard('sanctum')->user();
        if (!$user || !($user->currentAccessToken() instanceof PersonalAccessToken) || !$user->allowsWebLogin()) {
            throw new ApiException('未登录或登陆已过期', 403);
        }

        if ($user->must_change_password && !in_array($request->route()?->getActionName(), [
            UserController::class . '@changePassword',
            UserController::class . '@checkLogin',
        ], true)) {
            throw new ApiException('请先修改初始密码', 403);
        }

        Auth::shouldUse('sanctum');

        return $next($request);
    }
}
