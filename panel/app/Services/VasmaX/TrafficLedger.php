<?php

namespace App\Services\VasmaX;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXDevice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class TrafficLedger
{
    public function ingest(int $serverId, array $payload, int $now): array
    {
        $batchKey = ['server_id' => $serverId, 'batch_id' => $payload['batch_id']];
        $batchHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $previous = DB::table('v2_vasmax_traffic_batches')->where($batchKey)->first();
        if ($previous) {
            abort_unless(hash_equals($previous->payload_hash, $batchHash), 409, 'Traffic batch ID conflict');
            return ['batch_id' => $payload['batch_id'], 'accepted' => (int) $previous->accepted,
                'duplicates' => (int) $previous->duplicates];
        }

        $server = Server::query()->findOrFail($serverId);
        $accepted = 0;
        $duplicates = 0;
        foreach ($payload['events'] as $event) {
            $hash = hash('sha256', json_encode($event, JSON_THROW_ON_ERROR));
            $existing = DB::table('v2_vasmax_traffic_events')->where('event_id', $event['event_id'])->first();
            if ($existing !== null) {
                abort_unless((int) $existing->server_id === $serverId && hash_equals($existing->payload_hash, $hash), 409, 'Traffic event ID conflict');
                ++$duplicates;
                continue;
            }
            $user = User::query()->lockForUpdate()->findOrFail($event['user_id']);
            $authorized = DB::table('v2_vasmax_node_authorized_users')
                ->where('server_id', $serverId)->where('user_id', $user->id)
                ->where('first_offered_at', '<=', $event['collected_at'] + 300)->exists();
            abort_unless($authorized, 403, 'User was not authorized for this node');
            // A delayed report may arrive after an account changes groups or a device is revoked.
            if ($event['device_id'] !== null) {
                abort_unless(DB::table('v2_vasmax_node_device_apply')->where('server_id', $serverId)
                    ->where('device_id', $event['device_id'])->exists(), 422, 'Device was not assigned to this node');
                abort_unless(VasmaXDevice::query()->where('id', $event['device_id'])->where('user_id', $user->id)->exists(), 422, 'Unknown device attribution');
            }
            $rate = $server->getCurrentRate($event['collected_at']);
            abort_unless(is_finite($rate) && $rate >= 0 && $rate <= 1000, 422, 'Invalid node traffic rate');
            $upload = (int) floor($event['upload_bytes'] * $rate);
            $download = (int) floor($event['download_bytes'] * $rate);
            abort_if($upload < 0 || $download < 0 || $upload > 9000000000000000 || $download > 9000000000000000, 422, 'Invalid charged bytes');
            $lastReset = $user->last_reset_at;
            $uncertain = ($lastReset !== null && $event['sample_start'] < $lastReset && $event['collected_at'] >= $lastReset)
                || $event['measurement_status'] !== 'measured'
                || gmdate('Y-m-d', $event['sample_start']) !== gmdate('Y-m-d', $event['collected_at']);
            DB::table('v2_vasmax_traffic_events')->insert([
                'event_id' => $event['event_id'], 'batch_id' => $payload['batch_id'],
                'server_id' => $serverId, 'user_id' => $user->id, 'device_id' => $event['device_id'],
                'core' => $event['core'], 'sequence' => $event['sequence'],
                'upload_bytes' => $event['upload_bytes'], 'download_bytes' => $event['download_bytes'],
                'charged_upload_bytes' => $upload, 'charged_download_bytes' => $download,
                'sample_start' => $event['sample_start'], 'collected_at' => $event['collected_at'],
                'measurement_status' => $uncertain ? 'period_uncertain' : 'measured', 'payload_hash' => $hash,
            ]);
            // The legacy reset counter remains the authoritative total quota field.
            if ($lastReset === null || $event['collected_at'] >= $lastReset) {
                $user->u += $upload;
                $user->d += $download;
            }
            $user->t = $now;
            $user->saveOrFail();
            foreach ([gmdate('Y-m-d', $event['collected_at']), gmdate('Y-m', $event['collected_at'])] as $period) {
                DB::table('v2_vasmax_traffic_periods')->insertOrIgnore([
                    'user_id' => $user->id, 'period' => $period,
                    'upload_bytes' => 0, 'download_bytes' => 0, 'uncertain_events' => 0,
                ]);
                DB::table('v2_vasmax_traffic_periods')->where('user_id', $user->id)->where('period', $period)->incrementEach([
                    'upload_bytes' => $upload, 'download_bytes' => $download, 'uncertain_events' => $uncertain ? 1 : 0,
                ]);
            }
            ++$accepted;
        }
        DB::table('v2_vasmax_traffic_batches')->insert($batchKey + [
            'payload_hash' => $batchHash, 'accepted' => $accepted, 'duplicates' => $duplicates, 'received_at' => $now,
        ]);
        return ['batch_id' => $payload['batch_id'], 'accepted' => $accepted, 'duplicates' => $duplicates];
    }

    public function summary(User $user, ?int $now = null): array
    {
        $now ??= time();
        $current = ['daily' => gmdate('Y-m-d', $now), 'monthly' => gmdate('Y-m', $now)];
        $periods = DB::table('v2_vasmax_traffic_periods')->where('user_id', $user->id)
            ->whereIn('period', $current)->get()->keyBy('period');
        $result = ['timezone' => 'UTC', 'measurement_status' => 'partial'];
        foreach ($current as $key => $period) {
            $row = $periods->get($period);
            $used = $this->usedBytes($row);
            $hasMeasuredUsage = $row !== null && ($used > 0 || (int) $row->uncertain_events === 0);
            $limit = $user->{$key . '_quota_bytes'};
            $warning = $limit !== null && ($limit === 0 || $used >= $limit * .8);
            $result[$key] = [
                'period' => $period, 'used_bytes' => $hasMeasuredUsage ? $used : null, 'quota_bytes' => $limit, 'warning' => $warning,
                'measurement_status' => $row === null ? 'unknown' : ($hasMeasuredUsage ? 'recorded' : 'uncertain'),
                'upload_bytes' => $hasMeasuredUsage ? (string) $row->upload_bytes : null,
                'download_bytes' => $hasMeasuredUsage ? (string) $row->download_bytes : null,
                'remaining_bytes' => $limit === null || (!$hasMeasuredUsage && $limit !== 0)
                    ? null : max(0, (int) $limit - $used),
                'uncertain_events' => $row ? (int) $row->uncertain_events : null,
                'exhausted' => $limit !== null && $used >= $limit,
            ];
        }
        return $result;
    }

    public function allows(User $user): bool
    {
        if ($user->daily_quota_bytes === null && $user->monthly_quota_bytes === null) {
            return true;
        }
        $summary = $this->summary($user);
        foreach (['daily', 'monthly'] as $period) {
            if ($summary[$period]['exhausted']) {
                return false;
            }
        }
        return true;
    }

    /** @param Collection<int, User> $users @return array<int, true> */
    public function exhaustedAccounts(Collection $users, int $now): array
    {
        $limited = $users->filter(fn (User $user): bool => $user->daily_quota_bytes !== null || $user->monthly_quota_bytes !== null);
        if ($limited->isEmpty()) {
            return [];
        }
        $day = gmdate('Y-m-d', $now);
        $month = gmdate('Y-m', $now);
        $periods = DB::table('v2_vasmax_traffic_periods')->whereIntegerInRaw('user_id', $limited->pluck('id')->all())
            ->whereIn('period', [$day, $month])->get()->groupBy('user_id');
        $exhausted = [];
        foreach ($limited as $user) {
            $rows = $periods->get($user->id)?->keyBy('period');
            if (($user->daily_quota_bytes !== null && $this->usedBytes($rows?->get($day)) >= $user->daily_quota_bytes)
                || ($user->monthly_quota_bytes !== null && $this->usedBytes($rows?->get($month)) >= $user->monthly_quota_bytes)) {
                $exhausted[$user->id] = true;
            }
        }
        return $exhausted;
    }

    private function usedBytes(?object $row): int
    {
        $up = (int) ($row->upload_bytes ?? 0);
        $down = (int) ($row->download_bytes ?? 0);
        return min($up, PHP_INT_MAX - $down) + $down;
    }
}
