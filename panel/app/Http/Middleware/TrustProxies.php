<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    protected $headers = Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO;

    protected function proxies(): array
    {
        return array_values(array_filter(config('app.trusted_proxy_cidrs', []), static function (string $proxy): bool {
            [$address, $prefix] = array_pad(explode('/', $proxy, 2), 2, null);
            if (!filter_var($address, FILTER_VALIDATE_IP)) {
                return false;
            }

            $bits = str_contains($address, ':') ? 128 : 32;
            return $prefix === null || (ctype_digit($prefix) && (int) $prefix > 0 && (int) $prefix <= $bits);
        }));
    }
}
