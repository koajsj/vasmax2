<?php

namespace App\Http\Controllers\V2\Server;

use App\Models\VasmaXNodeCredential;
use App\Services\VasmaX\FlowPolicy;
use App\Services\VasmaX\SignedNodeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FlowStateController
{
    private const CACHE_HEADERS = ['Cache-Control' => 'no-store'];

    public function __construct(private readonly SignedNodeRequest $signed, private readonly FlowPolicy $policy) {}

    public function fetch(Request $request): Response
    {
        $result = $this->signed->execute($request, 1024, function (VasmaXNodeCredential $node, string $body, int $now) use ($request): array {
            $payload = $this->decode($body);
            $bound = ($payload['bound_lease'] ?? false) === true;
            abort_unless(count($payload) === ($bound ? 3 : 2), 422, 'Invalid flow state request');
            $state = $this->policy->offer($node, $payload['core'], $payload['journal_id'], $now, $bound);
            // One signed lease bundle per single-use request. Each subject is scoped by its user/device and credential version.
            $state['lease_id'] = $request->header('X-VasmaX-Nonce');
            $response = json_encode(['issued_at' => $now, 'data' => $state], JSON_THROW_ON_ERROR);
            $canonical = implode("\n", [
                'vasmax-flow-state-v1',
                $node->key_id,
                $request->header('X-VasmaX-Nonce'),
                hash('sha256', $response),
            ]);

            return ['body' => $response, 'signature' => hash_hmac('sha256', $canonical, hex2bin($node->secret))];
        });

        return new Response($result['body'], 200, self::CACHE_HEADERS + [
            'Content-Type' => 'application/json',
            'X-VasmaX-Response-Signature' => $result['signature'],
        ]);
    }

    public function acknowledge(Request $request): JsonResponse
    {
        return $this->signed->executeForJson($request, 1024, function (VasmaXNodeCredential $node, string $body, int $now): array {
            $payload = $this->decode($body);
            $keys = ['core', 'journal_id', 'version', 'status', 'pending_closures'];
            abort_unless(array_diff(array_keys($payload), $keys) === []
                && is_int($payload['version'] ?? null) && $payload['version'] > 0
                && in_array($payload['status'] ?? null, ['applied', 'failed'], true)
                && (!array_key_exists('pending_closures', $payload) || ($payload['status'] === 'applied'
                    && is_int($payload['pending_closures']) && $payload['pending_closures'] >= 0
                    && $payload['pending_closures'] <= 250000)), 422, 'Invalid flow apply receipt');

            return $this->policy->acknowledge($node, $payload, $now);
        });
    }

    private function decode(string $body): array
    {
        $payload = json_decode($body, true, 4);
        abort_unless(is_array($payload) && in_array($payload['core'] ?? null, ['xray', 'sing-box'], true)
            && is_string($payload['journal_id'] ?? null)
            && preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $payload['journal_id']),
            422, 'Invalid flow core identity');

        return $payload;
    }
}
