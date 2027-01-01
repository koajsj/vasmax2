<?php

namespace App\Services\VasmaX;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXNodeCredential;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class LegacyTrafficLedger
{
    public const MAX_FUTURE_SAMPLE_SECONDS = 300;

    private const RECEIPTS = 'v2_vasmax_legacy_traffic_receipts';

    public function ingest(Server $node, array $batch, string $body): array
    {
        return DB::transaction(function () use ($node, $batch, $body): array {
            [$server, $credential] = $this->lockTrafficNode($node);
            $receipts = DB::table(self::RECEIPTS)->where('server_id', $server->id);
            $id = $batch['batch_id'];
            $sequence = $batch['batch_sequence'];
            $hash = hash('sha256', $body);
            $previous = (clone $receipts)->where('batch_id', $id)->lockForUpdate()->first();
            if ($previous) {
                abort_unless(hash_equals($previous->payload_hash, $hash), 409, 'Traffic batch ID conflict');
                return $this->ack($id, (int) $previous->batch_sequence, (int) $previous->accepted, (int) $previous->skipped);
            }

            $this->requireLegacyMode($credential);
            $last = (int) (clone $receipts)->orderByDesc('batch_sequence')->lockForUpdate()->value('batch_sequence');
            abort_if($last === PHP_INT_MAX || $sequence !== $last + 1, 409, 'Unexpected traffic batch sequence');

            $now = time();
            $collectedAt = $batch['events'][0]['collected_at'];
            abort_if($collectedAt > $now + self::MAX_FUTURE_SAMPLE_SECONDS, 422, 'Invalid traffic sample time');
            $rate = $server->getCurrentRate($collectedAt);
            $this->validateRate($rate);
            $users = $this->authorizedUsers($server, array_column($batch['events'], 'user_id'), true);
            $raw = [];
            $charged = [];
            $periods = new PeriodUsage();
            $excluded = [];
            $accepted = 0;
            foreach ($batch['events'] as $event) {
                $uid = $event['user_id'];
                $user = $users->get($uid);
                if ($user === null) {
                    $excluded[] = [
                        'user_id' => $uid, 'collected_at' => $collectedAt,
                        'upload_bytes' => $event['upload_bytes'], 'download_bytes' => $event['download_bytes'],
                    ];
                    continue;
                }
                ++$accepted;
                $raw[$uid] ??= [0, 0];
                $charged[$uid] ??= [0, 0];
                $sample = [(int) floor($event['upload_bytes'] * $rate), (int) floor($event['download_bytes'] * $rate)];
                $periods->sample($uid, $event['sample_start'], $collectedAt,
                    $sample[0], $sample[1], ($event['measurement_status'] ?? null) === 'measured');
                foreach (['upload_bytes', 'download_bytes'] as $direction => $key) {
                    $raw[$uid][$direction] += $event[$key];
                    if ($user->last_reset_at === null || $collectedAt >= $user->last_reset_at) {
                        $charged[$uid][$direction] += $sample[$direction];
                    }
                }
            }

            $this->postCharges($charged, $now);
            $periods->record($now);
            if ($raw !== []) {
                $server->rate = $rate;
                $details = $server->toArray();
                $recordAt = strtotime(date('Y-m-d', $collectedAt));
                // Both projections and the account counters commit with the receipt.
                (new StatUserJob($details, $raw, $server->type))->record($recordAt);
                (new StatServerJob($details, $raw, $server->type))->record($recordAt);
            }

            $skipped = count($excluded);
            $receipts->insert([
                'server_id' => $server->id,
                'batch_id' => $id,
                'batch_sequence' => $sequence,
                'payload_hash' => $hash,
                'accepted' => $accepted,
                'skipped' => $skipped,
                'excluded_counters' => $skipped === 0 ? null : json_encode($excluded, JSON_THROW_ON_ERROR),
                'received_at' => $now,
            ]);
            return $this->ack($id, $sequence, $accepted, $skipped);
        }, 3);
    }

    /** Called while the node and selected account rows are locked. */
    public function creditUnversioned(Collection $users, array $raw, float $rate, int $receivedAt): void
    {
        $this->validateRate($rate);
        $charged = [];
        $periods = new PeriodUsage();
        foreach ($raw as $id => [$up, $down]) {
            $sample = [(int) round($up * $rate), (int) round($down * $rate)];
            $periods->sample($id, $receivedAt, $receivedAt, $sample[0], $sample[1], false);
            $reset = $users->get($id)?->last_reset_at;
            // Coarse wall-clock equality cannot prove the old report belongs
            // after the reset. Keep it in history, not in the new quota.
            if ($reset === null || $receivedAt > (int) $reset) {
                $charged[$id] = $sample;
            }
        }
        $this->postCharges($charged, $receivedAt);
        $periods->record($receivedAt);
    }

    /** Fence serialized jobs from older releases against the cutover marker. */
    public function processHistoricalJob(int $serverId, Closure $write): void
    {
        DB::transaction(function () use ($serverId, $write): void {
            $credential = VasmaXNodeCredential::query()->whereKey($serverId)->lockForUpdate()->first();
            Server::query()->lockForUpdate()->findOrFail($serverId);
            if ($credential?->flow_journal_from !== null) {
                throw new \RuntimeException('Historical traffic job requires reconciliation after FlowCore cutover');
            }
            $write();
        }, 3);
    }

    /** Old serialized jobs carry only a day bucket, not the receive time. */
    public function creditHistorical(array $raw, float $rate, int $dayStart): void
    {
        $this->validateRate($rate);
        $now = time();
        if ($dayStart <= 0 || $dayStart > $now) {
            throw new \RuntimeException('Historical traffic job has no valid recorded day');
        }
        $nextDay = strtotime('+1 day', $dayStart);
        $users = User::query()->whereIntegerInRaw('id', array_keys($raw))->orderBy('id')->lockForUpdate()
            ->get(['id', 'last_reset_at'])->keyBy('id');
        $charged = [];
        $periods = new PeriodUsage();
        $dayEnd = min($now, $nextDay - 1);
        foreach ($raw as $id => [$up, $down]) {
            $user = $users->get($id);
            if ($user === null) {
                continue;
            }
            $sample = [(int) round($up * $rate), (int) round($down * $rate)];
            $periods->sample($id, $dayStart, $dayEnd, $sample[0], $sample[1], false);
            $reset = $user->last_reset_at;
            if ($reset !== null && (int) $reset >= $dayStart) {
                if ((int) $reset < $nextDay) {
                    throw new \RuntimeException('Historical traffic job shares the quota reset day and requires reconciliation');
                }
                // Its known day is entirely before the current reset.
                continue;
            }
            $charged[$id] = $sample;
        }
        $this->postCharges($charged, $dayStart);
        $periods->record($now);
    }

    private function postCharges(array $charged, int $at): void
    {
        ksort($charged, SORT_NUMERIC);
        foreach ($charged as $uid => [$upload, $download]) {
            if ($upload === 0 && $download === 0) {
                continue;
            }
            abort_if($upload < 0 || $download < 0, 409, 'Invalid account traffic charge');
            $posted = User::query()->whereKey($uid)
                ->where('u', '<=', PHP_INT_MAX - $upload)->where('d', '<=', PHP_INT_MAX - $download)
                // Eloquent forwards incrementEach but returns the builder, not the affected-row count.
                ->toBase()
                ->incrementEach(['u' => $upload, 'd' => $download], ['t' => DB::raw("CASE WHEN COALESCE(t, 0) > {$at} THEN t ELSE {$at} END")]);
            abort_unless($posted === 1, 409, 'Account traffic counter would overflow');
        }
    }

    private function validateRate(float $rate): void
    {
        abort_if(!is_finite($rate) || $rate < 0 || $rate > Server::MAX_TRAFFIC_RATE, 409, 'Invalid node traffic multiplier');
    }

    public function lockTrafficNode(Server $node): array
    {
        // Match the signed request's credential-first lock order.
        $credential = VasmaXNodeCredential::query()->where('server_id', $node->id)->lockForUpdate()->first();
        $server = Server::query()->lockForUpdate()->findOrFail($node->id);
        return [$server, $credential];
    }

    public function requireUnversionedMode(Server $server, ?VasmaXNodeCredential $credential): void
    {
        $this->requireLegacyMode($credential);
        abort_if(DB::table(self::RECEIPTS)->where('server_id', $server->id)->lockForUpdate()->first(['batch_id']),
            409, 'This node requires versioned traffic batches');
    }

    public function authorizedUsers(Server $server, array $ids, bool $lock = false): Collection
    {
        return User::query()->whereIntegerInRaw('id', $ids)->whereIn('group_id', $server->group_ids ?? [])
            ->with('plan:id,archived_at,allowed_protocols,allowed_node_ids')
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['id', 'plan_id', 'allowed_protocols', 'allowed_node_ids', 'last_reset_at'])
            ->filter(fn (User $user): bool => AccountPolicy::permits($user, $server))->keyBy('id');
    }

    private function requireLegacyMode(?VasmaXNodeCredential $credential): void
    {
        abort_if(config('vasmax.require_flow_core'), 409, 'The flow journal is required');
        abort_if($credential && ($credential->signed_traffic_at !== null || $credential->flow_journal_from !== null),
            409, 'Node uses signed traffic reporting');
    }

    private function ack(string $id, int $sequence, int $accepted, int $skipped): array
    {
        return ['batch_id' => $id, 'batch_sequence' => $sequence, 'accepted' => $accepted, 'duplicates' => 0, 'skipped' => $skipped];
    }
}
