<?php

namespace App\Http\Controllers\V2\Server;

use App\Models\VasmaXNodeCredential;
use App\Services\VasmaX\FlowPolicy;
use App\Services\VasmaX\NodeDesiredState;
use App\Services\VasmaX\SignedNodeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class VasmaXHeartbeatController
{
    public function __construct(private readonly SignedNodeRequest $signedRequests)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        return $this->signedRequests->executeForJson($request, 4096, function (VasmaXNodeCredential $credential, string $body, int $now): array {
            if ($credential->last_seen_at !== null && ($credential->last_seen_at < $now - 180 || $credential->last_seen_at > $now)) {
                NodeDesiredState::requireReconciliation((int) $credential->server_id);
            }
            $credential->last_seen_at = $now;
            $capabilities = $this->capabilities($body);
            // Heartbeat claims cannot establish or replace the signed policy negotiation.
            abort_if(in_array(FlowPolicy::BOUND_LEASE, $capabilities, true), 422, 'Reserved flow capability');
            if (FlowPolicy::supportsBoundLease($credential)) {
                $capabilities[] = FlowPolicy::BOUND_LEASE;
            }
            $credential->capabilities = $capabilities;
            $credential->save();

            return [
                'server_id' => (int) $credential->server_id,
                'last_seen_at' => $credential->last_seen_at,
            ];
        });
    }

    private function capabilities(string $body): array
    {
        $payload = json_decode($body, false, 4);
        $capabilities = $payload->capabilities ?? null;
        abort_unless(is_object($payload) && count(get_object_vars($payload)) === 1
            && is_array($capabilities) && count($capabilities) <= 32, 422, 'Invalid heartbeat capabilities');

        foreach ($capabilities as $capability) {
            abort_unless(is_string($capability) && preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/', $capability),
                422, 'Invalid heartbeat capabilities');
        }
        abort_if(count(array_unique($capabilities)) !== count($capabilities), 422, 'Duplicate heartbeat capability');

        return $capabilities;
    }
}
