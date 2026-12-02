<?php

namespace App\Services\VasmaX;

use App\Models\VasmaXNodeCredential;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SignedNodeRequest
{
    private const MAX_ACTIVE_NONCES = 2048;
    private const NONCE_CLOCK_GRACE_SECONDS = 300;

    /** @param Closure(VasmaXNodeCredential, string, int): array $handle */
    public function execute(Request $request, int $maxBodyBytes, Closure $handle): array
    {
        abort_unless($request->isSecure(), 400, 'HTTPS required');
        $path = $request->getRequestUri();
        abort_if(str_contains($path, '?'), 400, 'Query parameters are not accepted');

        $keyId = $this->readHeader($request, 'X-VasmaX-Key-Id', '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/');
        $timestamp = $this->readHeader($request, 'X-VasmaX-Timestamp', '/\A[1-9][0-9]{0,9}\z/');
        $nonce = $this->readHeader($request, 'X-VasmaX-Nonce', '/\A[0-9a-f]{32}\z/');
        $signature = $this->readHeader($request, 'X-VasmaX-Signature', '/\A[0-9a-f]{64}\z/');
        $this->assertFresh((int) $timestamp, now()->timestamp);

        $body = $request->getContent();
        abort_if(strlen($body) > $maxBodyBytes, 413, 'Signed node request exceeds the body limit');

        $credential = VasmaXNodeCredential::query()->where('key_id', $keyId)->whereNull('revoked_at')->first();
        try {
            $secret = $credential?->secret;
        } catch (DecryptException) {
            abort(401, 'Invalid node authorization');
        }
        abort_unless(is_string($secret) && NodeSignature::matches(
            $secret, $signature, $request->getRealMethod(), $path, $keyId, $timestamp, $nonce, $body
        ), 401, 'Invalid node authorization');
        abort_unless($request->isJson(), 422, 'JSON request required');

        return DB::transaction(function () use ($keyId, $timestamp, $nonce, $body, $handle): array {
            // Rotation creates a new key ID. Holding the credential lock binds the nonce and write to the same key.
            $credential = VasmaXNodeCredential::query()
                ->where('key_id', $keyId)->whereNull('revoked_at')->lockForUpdate()->first();
            abort_if($credential === null, 401, 'Invalid node authorization');
            $now = now()->timestamp;
            $this->assertFresh((int) $timestamp, $now);

            $nonces = DB::table('v2_vasmax_node_nonces')->where('server_id', $credential->server_id);
            (clone $nonces)->where('expires_at', '<', $now)->delete();
            abort_if((clone $nonces)->where('nonce', $nonce)->exists(), 401, 'Invalid node authorization');
            abort_if($nonces->count() >= self::MAX_ACTIVE_NONCES, 429, 'Signed node request rate limit exceeded');
            $claimed = DB::table('v2_vasmax_node_nonces')->insertOrIgnore([
                'server_id' => $credential->server_id,
                'nonce' => $nonce,
                // Allow for clock differences between panel workers after signature expiry.
                'expires_at' => (int) $timestamp + NodeSignature::CLOCK_SKEW_SECONDS + self::NONCE_CLOCK_GRACE_SECONDS,
            ]);
            abort_unless($claimed === 1, 401, 'Invalid node authorization');

            return $handle($credential, $body, $now);
        }, 3);
    }

    /** @param Closure(VasmaXNodeCredential, string, int): array $handle */
    public function executeForJson(Request $request, int $maxBodyBytes, Closure $handle): JsonResponse
    {
        $result = $this->execute($request, $maxBodyBytes, function (VasmaXNodeCredential $node, string $body, int $now) use ($request, $handle): array {
            $response = new JsonResponse(['data' => $handle($node, $body, $now)], 200, ['Cache-Control' => 'no-store']);
            if ($request->headers->all('X-VasmaX-Response-Signing') === ['v1']) {
                $canonical = implode("\n", [
                    'vasmax-node-response-v1',
                    $request->getRealMethod(),
                    $request->getRequestUri(),
                    $node->key_id,
                    $request->header('X-VasmaX-Nonce'),
                    hash('sha256', $response->getContent()),
                ]);
                $response->headers->set('X-VasmaX-Response-Signature', hash_hmac('sha256', $canonical, hex2bin($node->secret)));
            }

            return ['response' => $response];
        });

        return $result['response'];
    }

    private function readHeader(Request $request, string $name, string $pattern): string
    {
        $values = $request->headers->all($name);
        abort_unless(count($values) === 1 && preg_match($pattern, $values[0]), 401, 'Invalid node authorization');

        return $values[0];
    }

    private function assertFresh(int $timestamp, int $now): void
    {
        abort_if(abs($now - $timestamp) > NodeSignature::CLOCK_SKEW_SECONDS, 401, 'Invalid node authorization');
    }
}
