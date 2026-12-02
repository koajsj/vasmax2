<?php

namespace App\Http\Controllers\V2\Server;

use App\Models\VasmaXNodeCredential;
use App\Services\VasmaX\SignedNodeRequest;
use App\Services\VasmaX\TrafficLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class VasmaXTrafficController
{
    public function __invoke(Request $request, SignedNodeRequest $signed, TrafficLedger $ledger): JsonResponse
    {
        $result = $signed->execute($request, 131072, function (VasmaXNodeCredential $credential, string $body, int $now) use ($ledger): array {
            abort_if(config('vasmax.require_flow_core') || $credential->flow_journal_from !== null,
                409, 'The flow journal is required');
            $decoded = json_decode($body, true);
            abort_unless(is_array($decoded), 422, 'Invalid traffic payload');
            $data = Validator::make($decoded, [
                'version' => ['required', 'integer', 'in:1'],
                'batch_id' => ['required', 'string', 'regex:/\\A[0-9a-f]{32}\\z/'],
                'events' => ['required', 'list', 'min:1', 'max:100'],
                'events.*.event_id' => ['required', 'string', 'regex:/\\A[0-9a-f]{64}\\z/', 'distinct'],
                'events.*.user_id' => ['required', 'integer', 'min:1'],
                'events.*.device_id' => ['present', 'nullable', 'string', 'regex:/\\A[0-9a-f]{32}\\z/'],
                'events.*.core' => ['required', 'in:xray,singbox'],
                'events.*.sequence' => ['required', 'integer', 'min:1', 'distinct'],
                'events.*.upload_bytes' => ['required', 'integer', 'min:0', 'max:9000000000000'],
                'events.*.download_bytes' => ['required', 'integer', 'min:0', 'max:9000000000000'],
                'events.*.sample_start' => ['required', 'integer', 'min:1'],
                'events.*.collected_at' => ['required', 'integer', 'min:1', 'max:' . ($now + 300)],
                'events.*.measurement_status' => ['required', 'in:measured,counter_reset'],
            ])->validate();
            foreach ($data['events'] as $event) {
                abort_if($event['sample_start'] > $event['collected_at'], 422, 'Invalid traffic interval');
            }
            // SignedNodeRequest holds this credential row lock through ingestion.
            $credential->signed_traffic_at ??= $now;
            $credential->saveOrFail();
            return $ledger->ingest((int) $credential->server_id, $data, $now);
        });
        return new JsonResponse(['data' => $result], 200, ['Cache-Control' => 'no-store']);
    }
}
