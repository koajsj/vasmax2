<?php

namespace App\Services\VasmaX;

final class NodeSignature
{
    public const CLOCK_SKEW_SECONDS = 300;

    public static function matches(
        string $secret,
        string $signature,
        string $method,
        string $path,
        string $keyId,
        string $timestamp,
        string $nonce,
        string $body,
    ): bool {
        if (!preg_match('/\A[0-9a-f]{64}\z/', $secret)) {
            return false;
        }

        $canonical = implode("\n", [
            'vasmax-node-v1',
            $method,
            $path,
            $keyId,
            $timestamp,
            $nonce,
            hash('sha256', $body),
        ]);

        return hash_equals(hash_hmac('sha256', $canonical, hex2bin($secret)), $signature);
    }
}
