<?php

namespace App\Http\Controllers\V2\Server;

use App\Models\VasmaXNodeCredential;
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
        $data = $this->signedRequests->execute($request, 4096, function (VasmaXNodeCredential $credential, string $body, int $now): array {
            $credential->last_seen_at = max($credential->last_seen_at ?? 0, $now);
            $credential->capabilities = $this->capabilities($body);
            $credential->save();

            return [
                'server_id' => (int) $credential->server_id,
                'last_seen_at' => $credential->last_seen_at,
            ];
        });

        return new JsonResponse(['data' => $data], 200, ['Cache-Control' => 'no-store']);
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
