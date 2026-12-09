<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ValidateWebOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('app.web_domain')) {
            $hosts = array_filter([
                config('app.web_domain'),
                config('app.web_admin_domain'),
                config('app.web_user_domain'),
            ]);

            abort_unless(in_array($request->getHost(), $hosts, true), 421);
        }

        // Even without a host allowlist, refuse plaintext production requests.
        abort_if(app()->environment('production') && !$request->isSecure(), 400, 'HTTPS required');

        return $next($request);
    }
}
