<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Services\SubscriptionCatalog;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class Client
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
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        $token = $request->route('token') ?? $request->input('token');
        if ($deviceId = $request->route('device')) {
            $device = VasmaXDevice::query()->whereNull('revoked_at')->whereNull('deleted_at')->find($deviceId);
            $user = $device ? User::find($device->user_id) : null;
            abort_unless($user && !$user->proxyAccessBlocked() && is_string($token)
                && hash_equals(SubscriptionCatalog::deviceFeedToken($user, $device), $token), 403);
            $request->attributes->set('subscription.device', $device);
            Auth::setUser($user);
            return $next($request);
        }
        abort_if($request->query->has('device'), 403);
        if (!is_string($token) || $token === '' || strlen($token) > 32) {
            throw new ApiException('token is null', 403);
        }
        try {
            $user = User::where('token', $token)->first();
        } catch (QueryException $exception) {
            Log::error('Subscription credential lookup failed', ['code' => $exception->getCode()]);
            throw new ApiException('subscription unavailable', 503);
        }
        if (!$user || !hash_equals($user->token, $token) || $user->proxyAccessBlocked()) {
            throw new ApiException('token is error', 403);
        }

        Auth::setUser($user);
        return $next($request);
    }
}
