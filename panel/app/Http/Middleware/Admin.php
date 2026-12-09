<?php

namespace App\Http\Middleware;

use App\Services\Auth\AdminAccess;
use App\Services\Auth\WebCredentials;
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
        $token = $user?->currentAccessToken();

        if (!$token instanceof PersonalAccessToken || !$user->is_admin || !$user->allowsWebLogin()
            || WebCredentials::requiresPasswordChange($user, $token)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        
        abort_unless(AdminAccess::allows($user, $request), 403);
        Auth::shouldUse('sanctum');

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }
}
