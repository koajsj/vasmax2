<?php

namespace App\Http\Controllers\V2\Server;

use App\Models\VasmaXNodeCredential;
use App\Services\VasmaX\FlowJournal;
use App\Services\VasmaX\SignedNodeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class FlowJournalController
{
    private const UUID = 'regex:/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/';
    private const HEX_ID = 'regex:/\A[0-9a-f]{32}\z/';
    private const DOMAIN = 'regex:/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/';

    public function compact(Request $request, SignedNodeRequest $signed, FlowJournal $journal): JsonResponse
    {
        return $signed->executeForJson($request, 512, function (VasmaXNodeCredential $credential, string $body, int $now) use ($journal): array {
            $decoded = json_decode($body, true, 4);
            abort_unless(is_array($decoded) && count($decoded) === 3, 422, 'Invalid flow WAL acknowledgement');
            $data = Validator::make($decoded, [
                'core' => ['required', 'string', 'in:xray,sing-box'],
                'journal_id' => ['required', 'string', self::UUID],
                'acknowledged' => ['required', 'integer:strict', 'min:1', 'max:9007199254740991'],
            ])->validate();

            return [
                'journal_id' => $data['journal_id'],
                'packed_sequence' => $journal->compact($credential, $data['core'], $data['journal_id'], $data['acknowledged']),
            ];
        });
    }

    public function __invoke(Request $request, SignedNodeRequest $signed, FlowJournal $journal): JsonResponse
    {
        return $signed->executeForJson($request, 131072, function (VasmaXNodeCredential $credential, string $body, int $now) use ($journal): array {
            $decoded = json_decode($body, true, 8);
            abort_unless(is_array($decoded) && count($decoded) === 4, 422, 'Invalid flow journal batch');
            $data = Validator::make($decoded, [
                'version' => ['required', 'integer', 'in:1'],
                'core' => ['required', 'string', 'in:xray,sing-box'],
                'journal_id' => ['required', 'string', self::UUID],
                'events' => ['required', 'list', 'min:1', 'max:200'],
                'events.*' => ['required', 'array:sequence,kind,recorded_at,connection_id,user_id,device_id,network,domain,destination_ip,direction,bytes,grant_id,endpoint_write'],
                'events.*.sequence' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
                'events.*.kind' => ['required', 'string', 'in:opened,transfer,uncertain,closed,lost,grant_sealed'],
                'events.*.recorded_at' => ['required', 'integer', 'min:1', 'max:' . ($now + 300)],
                'events.*.connection_id' => ['required', 'string', self::UUID],
                'events.*.user_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
                'events.*.device_id' => ['nullable', 'string', self::HEX_ID],
                'events.*.network' => ['required', 'string', 'in:tcp,udp'],
                'events.*.domain' => ['nullable', 'string', 'max:253', self::DOMAIN],
                'events.*.destination_ip' => ['nullable', 'ip'],
                'events.*.direction' => ['nullable', 'string', 'in:upload,download'],
                'events.*.endpoint_write' => ['sometimes', 'required', 'boolean'],
                'events.*.bytes' => ['required', 'integer', 'between:0,65536'],
                'events.*.grant_id' => ['nullable', 'string', self::HEX_ID],
            ])->validate();
            abort_unless($data['version'] === 1, 422, 'Invalid flow journal version');
            $previous = null;
            foreach ($data['events'] as &$event) {
                foreach (['sequence', 'recorded_at', 'user_id', 'bytes'] as $field) {
                    abort_unless(is_int($event[$field]), 422, 'Flow journal numbers must be integers');
                }
                abort_if($previous !== null && $event['sequence'] !== $previous + 1, 422, 'Flow journal requires contiguous events');
                $previous = $event['sequence'];
                foreach (['device_id', 'domain', 'destination_ip', 'direction', 'grant_id'] as $field) {
                    $event[$field] = ($event[$field] ?? '') === '' ? null : $event[$field];
                }
                $metered = in_array($event['kind'], ['transfer', 'uncertain'], true);
                if (array_key_exists('endpoint_write', $event)) {
                    abort_unless($event['endpoint_write'] === true && $metered && $data['core'] === 'xray'
                        && ($event['direction'] === 'upload' || ($event['direction'] === 'download' && $event['network'] === 'tcp')), 422, 'Invalid endpoint write measurement');
                }
                if ($event['kind'] === 'grant_sealed') {
                    abort_unless($event['connection_id'] === '00000000-0000-0000-0000-000000000000'
                        && $event['network'] === 'tcp' && $event['bytes'] === 0 && $event['grant_id'] !== null
                        && $event['device_id'] === null && $event['domain'] === null && $event['destination_ip'] === null
                        && $event['direction'] === null, 422, 'Invalid grant seal');
                    ksort($event);
                    continue;
                }
                abort_unless($metered ? $event['direction'] !== null
                    : ($event['direction'] === null && $event['grant_id'] === null && $event['bytes'] === 0), 422, 'Invalid flow event measurement');
                abort_if($event['domain'] !== null && filter_var($event['domain'], FILTER_VALIDATE_IP), 422, 'IP must be separate from domain');
                ksort($event);
            }
            unset($event);
            return $journal->ingest($credential, $data['core'], $data['journal_id'], $data['events'], $now);
        });
    }
}
