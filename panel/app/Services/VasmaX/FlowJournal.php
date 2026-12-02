<?php

namespace App\Services\VasmaX;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Models\VasmaXNodeCredential;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class FlowJournal
{
    public function __construct(private readonly FlowPolicy $policy, private readonly FlowStatistics $statistics) {}

    public function ingest(VasmaXNodeCredential $credential, string $core, string $journalId, array $events, int $now): array
    {
        // SignedNodeRequest serializes both transport selection and ingestion by node.
        $serverId = (int) $credential->server_id;
        Server::query()->findOrFail($serverId, ['id']);
        $journalKey = ['server_id' => $serverId, 'core' => $core, 'journal_id' => $journalId];
        $journals = DB::table('v2_vasmax_flow_journals');
        $journal = (clone $journals)->where($journalKey)->first();
        if ($journal === null) {
            // A delayed first batch can outlive a protocol change or credential rotation.
            $offered = DB::table('v2_vasmax_flow_state')->where($journalKey)->exists()
                || DB::table('v2_vasmax_flow_grants')->where($journalKey)->exists();
            abort_unless($offered, 403, 'Flow journal was not offered policy for this node and core');
        }
        $lastSequence = (int) ($journal->last_sequence ?? 0);
        abort_if($events[0]['sequence'] > $lastSequence + 1, 409, 'Flow journal sequence gap');
        $rowId = $journal === null ? $journals->insertGetId($journalKey) : (int) $journal->id;
        $ack = end($events)['sequence'];

        $previous = DB::table('v2_vasmax_flow_event_receipts')->where('journal_row_id', $rowId)
            ->whereBetween('sequence', [$events[0]['sequence'], min($lastSequence, $ack)])
            ->pluck('payload_hash', 'sequence');
        $new = [];
        $receipts = [];
        foreach ($events as $event) {
            $sequence = $event['sequence'];
            $hash = hash('sha256', json_encode($event, JSON_THROW_ON_ERROR));
            if ($sequence <= $lastSequence) {
                $expected = $previous->get($sequence);
                abort_unless(is_string($expected) && hash_equals($expected, $hash), 409, 'Flow journal event conflict');
                continue;
            }
            $new[] = $event;
            $receipts[] = ['journal_row_id' => $rowId, 'sequence' => $sequence, 'payload_hash' => $hash];
        }

        if ($new !== []) {
            $this->selectFlowAccounting($credential, $new, $now);
            $users = User::query()->whereIn('id', array_unique(array_column($new, 'user_id')))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $flows = array_filter($new, fn (array $event): bool => $event['kind'] !== 'grant_sealed');
            $this->recordConnections($serverId, $rowId, $flows);
            $this->credit($serverId, $core, $journalId, $new, $users);
            $this->statistics->record($serverId, $core, $flows, $this->statistics->domainRetainedFrom($now));
            DB::table('v2_vasmax_flow_event_receipts')->insert($receipts);
            (clone $journals)->where('id', $rowId)->update(['last_sequence' => $ack]);
        }

        return [
            'journal_id' => $journalId,
            'ack_sequence' => $ack,
            'accepted' => count($new),
            'duplicates' => count($events) - count($new),
        ];
    }

    private function selectFlowAccounting(VasmaXNodeCredential $credential, array $events, int $now): void
    {
        $earliest = $credential->flow_journal_from;
        if ($earliest === null) {
            $lastLegacy = DB::table('v2_vasmax_traffic_events')->where('server_id', $credential->server_id)->max('collected_at');
            $earliest = $lastLegacy === null ? 1 : (int) $lastLegacy + 1;
        }
        abort_if(min(array_column($events, 'recorded_at')) < $earliest, 409, 'Flow journal overlaps legacy traffic history');

        if ($credential->flow_journal_from === null) {
            $credential->flow_journal_from = $earliest;
            $credential->signed_traffic_at ??= $now;
            $credential->saveOrFail();
        }
    }

    private function recordConnections(int $serverId, int $journalRowId, array $events): void
    {
        $table = DB::table('v2_vasmax_flow_connections');
        $old = (clone $table)->where('journal_row_id', $journalRowId)
            ->whereIn('connection_id', array_unique(array_column($events, 'connection_id')))
            ->get()->keyBy('connection_id');
        $changes = [];
        foreach ($events as $event) {
            $id = $event['connection_id'];
            $current = $changes[$id] ?? (array) $old->get($id);
            $seen = $event['recorded_at'];
            if ($event['kind'] === 'opened') {
                abort_if($current !== [], 409, 'Connection is already recorded');
                $this->authorizeOpening($serverId, $event);
                $changes[$id] = [
                    'journal_row_id' => $journalRowId, 'connection_id' => $id,
                    'user_id' => $event['user_id'], 'device_id' => $event['device_id'], 'network' => $event['network'],
                    'status' => 'open', 'started_at' => $seen, 'last_observed_at' => $seen, 'ended_at' => null,
                ];
                continue;
            }

            abort_unless($current !== [] && $current['status'] === 'open' && (int) $current['user_id'] === $event['user_id']
                && $current['device_id'] === $event['device_id'] && $current['network'] === $event['network'], 422, 'Invalid connection event identity');
            $current['last_observed_at'] = max((int) $current['last_observed_at'], $seen);
            if (in_array($event['kind'], ['closed', 'lost'], true)) {
                $current['status'] = $event['kind'];
                $current['ended_at'] = $seen;
            }
            $changes[$id] = $current;
        }
        foreach (array_chunk($changes, 100) as $rows) {
            $table->upsert($rows, ['journal_row_id', 'connection_id'], ['status', 'last_observed_at', 'ended_at']);
        }
    }

    private function authorizeOpening(int $serverId, array $event): void
    {
        $authorized = DB::table('v2_vasmax_node_authorized_users')
            ->where('server_id', $serverId)->where('user_id', $event['user_id'])
            ->where('first_offered_at', '<=', $event['recorded_at'] + 300)->exists();
        abort_unless($authorized, 403, 'Flow account was not offered to this node');

        if ($event['device_id'] !== null) {
            // Revoked and deleted registry tombstones keep their original owner.
            $assigned = DB::table('v2_vasmax_node_device_apply')->where('server_id', $serverId)
                ->where('device_id', $event['device_id'])->exists();
            $owned = VasmaXDevice::query()->whereKey($event['device_id'])->where('user_id', $event['user_id'])
                ->where('created_at', '<=', $event['recorded_at'] + 300)->exists();
            abort_unless($assigned && $owned, 422, 'Unknown flow device attribution');
        }
    }

    private function credit(int $serverId, string $core, string $journalId, array $events, Collection $users): void
    {
        $grants = [];
        $seals = [];
        $periods = [];
        $changed = [];
        foreach ($events as $event) {
            $userId = $event['user_id'];
            $user = $users->get($userId);
            abort_unless($user instanceof User, 422, 'Unknown flow account');
            $grantId = $event['grant_id'];
            if ($event['kind'] === 'grant_sealed') {
                abort_if(isset($seals[$grantId]), 409, 'Duplicate flow grant seal');
                $seals[$grantId] = $event;
                continue;
            }
            if (!in_array($event['kind'], ['transfer', 'uncertain'], true)) {
                continue;
            }

            $seen = $event['recorded_at'];
            $bytes = $event['bytes'];
            $uncertain = $event['kind'] === 'uncertain';
            abort_if($grantId !== null && isset($seals[$grantId]), 409, 'Transfer follows its grant seal');
            $key = implode('|', [$userId, $grantId, $seen, (int) $uncertain]);
            $grants[$key] ??= ['user_id' => $userId, 'grant_id' => $grantId, 'recorded_at' => $seen, 'bytes' => 0, 'uncertain' => $uncertain];
            $grants[$key]['bytes'] += $bytes;

            $up = !$uncertain && $event['direction'] === 'upload' ? $bytes : 0;
            $down = !$uncertain && $event['direction'] === 'download' ? $bytes : 0;
            foreach ([gmdate('Y-m-d', $seen), gmdate('Y-m', $seen)] as $period) {
                $bucket = $userId . '|' . $period;
                $periods[$bucket] ??= ['user_id' => $userId, 'period' => $period, 'upload_bytes' => 0, 'download_bytes' => 0, 'uncertain_events' => 0];
                $periods[$bucket]['upload_bytes'] += $up;
                $periods[$bucket]['download_bytes'] += $down;
                $periods[$bucket]['uncertain_events'] += (int) $uncertain;
            }
            if ($uncertain || $bytes === 0) {
                continue;
            }
            if ($user->last_reset_at === null || (int) $user->last_reset_at <= $seen) {
                $user->u += $up;
                $user->d += $down;
            }
            $user->t = max((int) $user->t, $seen);
            $changed[$userId] = $user;
        }

        foreach ($grants as $grant) {
            $this->policy->creditGrant($serverId, $core, $journalId, $grant['user_id'], $grant['grant_id'],
                $grant['recorded_at'], $grant['bytes'], $grant['uncertain']);
        }
        foreach ($seals as $event) {
            $this->policy->sealGrant($serverId, $core, $journalId, $event['user_id'], $event['grant_id'], $event['recorded_at']);
        }
        $table = DB::table('v2_vasmax_traffic_periods');
        foreach ($periods as $period) {
            $key = ['user_id' => $period['user_id'], 'period' => $period['period']];
            $table->insertOrIgnore($key);
            (clone $table)->where($key)->incrementEach(array_diff_key($period, $key));
        }
        foreach ($changed as $user) {
            $user->saveOrFail();
        }
    }
}
