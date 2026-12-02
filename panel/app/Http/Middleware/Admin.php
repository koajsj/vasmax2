<?php

namespace App\Http\Middleware;

use App\Services\Auth\AdminAccess;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Closure;
use App\Models\User;

class Admin
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        /** @var User|null $user */
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        $user = Auth::guard('sanctum')->user();
        
        if (!$user || !($user->currentAccessToken() instanceof PersonalAccessToken) || !$user->is_admin || !$user->allowsWebLogin() || $user->must_change_password) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        
        abort_unless(AdminAccess::allows($user, $request), 403);
        Auth::shouldUse('sanctum');

        return $next($request);
    }
}
