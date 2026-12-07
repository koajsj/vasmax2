<?php

namespace App\Services\VasmaX;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXNodeCredential;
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
            abort_if(!is_finite($rate) || $rate < 0 || $rate > 1000, 409, 'Invalid node traffic multiplier');
            $users = $this->authorizedUsers($server, array_column($batch['events'], 'user_id'), true);
            $raw = [];
            $charged = [];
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
                foreach (['upload_bytes', 'download_bytes'] as $direction => $key) {
                    $raw[$uid][$direction] += $event[$key];
                    if ($user->last_reset_at === null || $collectedAt >= $user->last_reset_at) {
                        $charged[$uid][$direction] += (int) floor($event[$key] * $rate);
                    }
                }
            }

            ksort($charged, SORT_NUMERIC);
            foreach ($charged as $uid => [$upload, $download]) {
                if ($upload === 0 && $download === 0) {
                    continue;
                }
                $posted = User::query()->whereKey($uid)
                    ->where('u', '<=', PHP_INT_MAX - $upload)->where('d', '<=', PHP_INT_MAX - $download)
                    ->incrementEach(['u' => $upload, 'd' => $download], ['t' => $now]);
                abort_unless($posted === 1, 409, 'Account traffic counter would overflow');
            }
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
