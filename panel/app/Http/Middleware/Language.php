<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\App;

class Language
{
    public function handle($request, Closure $next)
    {
        $locale = $request->header('content-language');
        if (!is_string($locale) || !preg_match('/\A[a-zA-Z]{2,8}(?:[-_][a-zA-Z0-9]{1,8}){0,3}\z/', $locale)) {
            return $next($request);
        }
        $previous = App::getLocale();
        App::setLocale($locale);
        try {
            return $next($request);
        } finally {
            App::setLocale($previous);
        }
    }
}
