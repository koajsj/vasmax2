<?php

namespace App\Services\VasmaX;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXNodeCredential;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class FlowJournal
{
    public function __construct(
        private readonly FlowPolicy $policy,
        private readonly FlowStatistics $statistics,
        private readonly FlowConnectionHistory $history,
        private readonly FlowReceiptBlocks $blocks,
    ) {}

    public function ingest(VasmaXNodeCredential $credential, string $core, string $journalId, array $events, int $now): array
    {
        // SignedNodeRequest serializes both transport selection and ingestion by node.
        $serverId = (int) $credential->server_id;
        $server = Server::query()->lockForUpdate()->findOrFail($serverId);
        TrafficCutover::requireReady($credential, $server, $now);
        $journalKey = ['server_id' => $serverId, 'core' => $core, 'journal_id' => $journalId];
        $journals = DB::table('v2_vasmax_flow_journals');
        $journal = (clone $journals)->where($journalKey)->lockForUpdate()->first();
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

        $previous = $this->blocks->replayHashes($rowId, $events[0]['sequence'], min($lastSequence, $ack),
            (int) ($journal->packed_sequence ?? 0));
        $new = [];
        $receipts = [];
        foreach ($events as $event) {
            $sequence = $event['sequence'];
            $hash = hash('sha256', json_encode($event, JSON_THROW_ON_ERROR));
            if ($sequence <= $lastSequence) {
                $expected = $previous[$sequence] ?? null;
                abort_unless(is_string($expected) && hash_equals($expected, $hash), 409, 'Flow journal event conflict');
                continue;
            }
            $new[] = $event;
            $receipts[] = ['journal_row_id' => $rowId, 'sequence' => $sequence, 'payload_hash' => $hash];
        }

        if ($new !== []) {
            abort_if(min(array_column($new, 'recorded_at')) < (int) $credential->flow_journal_from,
                409, 'Flow journal overlaps reconciled traffic history');
            $users = User::query()->whereIn('id', array_unique(array_column($new, 'user_id')))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $flows = array_filter($new, fn (array $event): bool => $event['kind'] !== 'grant_sealed');
            $this->recordConnections($serverId, $rowId, $flows);
            $this->credit($serverId, $core, $journalId, $new, $users, $now);
            $this->statistics->record($serverId, $core, $flows, $now);
            $this->blocks->store($receipts);
            (clone $journals)->where('id', $rowId)->update(['last_sequence' => $ack]);
        }

        return [
            'journal_id' => $journalId,
            'ack_sequence' => $ack,
            'accepted' => count($new),
            'duplicates' => count($events) - count($new),
        ];
    }

    public function compact(VasmaXNodeCredential $credential, string $core, string $journalId, int $acknowledged): int
    {
        // Same lock order as ingest. An ACK from a different journal or node
        // cannot compact these receipts, even after rotation or a WAL rollback.
        Server::query()->lockForUpdate()->findOrFail($credential->server_id);
        $row = DB::table('v2_vasmax_flow_journals')->where([
            'server_id' => $credential->server_id, 'core' => $core, 'journal_id' => $journalId,
        ])->lockForUpdate()->first();
        abort_unless($row !== null, 409, 'Flow WAL is not known to this panel');

        return $this->blocks->pack($row, $acknowledged);
    }

    private function recordConnections(int $serverId, int $journalRowId, array $events): void
    {
        if ($events === []) {
            return;
        }
        $table = DB::table('v2_vasmax_flow_connections');
        $old = (clone $table)->where('journal_row_id', $journalRowId)
            ->whereIn('connection_id', array_unique(array_column($events, 'connection_id')))
            ->get()->keyBy('connection_id');
        $openings = array_filter($events, fn (array $event): bool => $event['kind'] === 'opened');
        $archived = $this->history->archivedIds($journalRowId, array_column($openings, 'connection_id'));
        $changes = [];
        foreach ($events as $event) {
            $id = $event['connection_id'];
            $current = $changes[$id] ?? (array) $old->get($id);
            $seen = $event['recorded_at'];
            if ($event['kind'] === 'opened') {
                abort_if($current !== [] || isset($archived[$id]), 409, 'Connection is already recorded');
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
        $this->authorizeOpenings($serverId, $openings);
        foreach (array_chunk($changes, 100) as $rows) {
            $table->upsert($rows, ['journal_row_id', 'connection_id'], ['status', 'last_observed_at', 'ended_at']);
        }
    }

    // Load evidence once per bounded journal batch. Compare each opening at its own event time.
    private function authorizeOpenings(int $serverId, array $openings): void
    {
        if ($openings === []) {
            return;
        }
        $offered = DB::table('v2_vasmax_node_authorized_users')->where('server_id', $serverId)
            ->whereIntegerInRaw('user_id', array_unique(array_column($openings, 'user_id')))
            ->pluck('first_offered_at', 'user_id');
        $ids = array_unique(array_filter(array_column($openings, 'device_id')));
        // Retain tombstones for delayed, already authorized traffic.
        $devices = $ids === [] ? [] : DB::table('v2_vasmax_node_device_apply as assignment')
            ->join('v2_vasmax_devices as device', 'device.id', '=', 'assignment.device_id')
            ->where('assignment.server_id', $serverId)->whereIn('assignment.device_id', $ids)
            ->get(['device.id', 'device.user_id', 'device.created_at'])->keyBy('id');

        foreach ($openings as $event) {
            $latest = $event['recorded_at'] + 300;
            $first = $offered->get($event['user_id']);
            abort_unless($first !== null && $first <= $latest, 403, 'Flow account was not offered to this node');
            if ($event['device_id'] !== null) {
                $device = $devices[$event['device_id']] ?? null;
                abort_unless($device && (int) $device->user_id === $event['user_id'] && $device->created_at <= $latest,
                    422, 'Unknown flow device attribution');
            }
        }
    }

    private function credit(int $serverId, string $core, string $journalId, array $events, Collection $users, int $now): void
    {
        $grants = [];
        $seals = [];
        $periods = new PeriodUsage();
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
                $periods->add($userId, $period, $up, $down, (int) $uncertain);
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
        $periods->record($now);
        foreach ($changed as $user) {
            $user->saveOrFail();
        }
    }
}
