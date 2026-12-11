<?php

namespace App\Http\Controllers\V1\Server;

use App\Services\VasmaX\LegacyTrafficLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class LegacyTrafficBatchController
{
    public function __invoke(Request $request, LegacyTrafficLedger $ledger): JsonResponse
    {
        abort_unless($request->isJson(), 422, 'JSON request required');
        $body = $request->getContent();
        abort_if(strlen($body) > 131072, 413, 'Traffic batch exceeds the body limit');
        $decoded = json_decode($body, true);
        abort_unless(is_array($decoded), 422, 'Invalid traffic batch');

        $batch = Validator::make($decoded, [
            'version' => ['required', 'integer:strict', 'in:2'],
            'batch_id' => ['required', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
            'batch_sequence' => ['required', 'integer:strict', 'min:1'],
            'events' => ['required', 'list', 'min:1', 'max:100'],
            'events.*.event_id' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/', 'distinct:strict'],
            'events.*.user_id' => ['required', 'integer:strict', 'min:1', 'max:4294967295'],
            'events.*.sequence' => ['required', 'integer:strict', 'min:1', 'max:100'],
            'events.*.upload_bytes' => ['required', 'integer:strict', 'min:0', 'max:9000000000000'],
            'events.*.download_bytes' => ['required', 'integer:strict', 'min:0', 'max:9000000000000'],
            'events.*.measurement_status' => ['sometimes', 'required', 'in:measured,counter_reset'],
            'events.*.sample_start' => ['required', 'integer:strict', 'min:1'],
            'events.*.collected_at' => ['required', 'integer:strict', 'min:1', 'max:' . (time() + LegacyTrafficLedger::MAX_FUTURE_SAMPLE_SECONDS)],
        ])->validate();
        $collectedAt = $batch['events'][0]['collected_at'];
        foreach ($batch['events'] as $i => $event) {
            abort_if($event['sequence'] !== $i + 1 || $event['collected_at'] !== $collectedAt
                || $event['sample_start'] > $collectedAt, 422, 'Invalid traffic sample order or interval');
        }

        return response()->json(['data' => $ledger->ingest($request->attributes->get('node_info'), $batch, $body)]);
    }
}
