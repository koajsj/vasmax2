<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\V2\VasmaXConnectionController;
use App\Models\StatServer;
use App\Models\User;
use App\Models\VasmaXAccessEvent;
use App\Models\VasmaXDevice;
use App\Models\VasmaXNodeCredential;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class VasmaXDashboardController
{
    private const HEARTBEAT_FRESHNESS_SECONDS = 180;

    public function __invoke(Request $request, VasmaXConnectionController $connections): JsonResponse
    {
        $scope = $request->validate(['scope' => ['sometimes', Rule::in(['full', 'snapshot', 'traffic'])]])['scope'] ?? 'full';
        $now = now()->toImmutable();
        $result = ['generated_at' => $now->timestamp];

        if ($scope !== 'snapshot') {
            $data = $request->validate([
                'days' => ['nullable', Rule::in(['1', '7', '30'])],
                'start' => ['required_with:end', 'nullable', 'date_format:Y-m-d'],
                'end' => ['required_with:start', 'nullable', 'date_format:Y-m-d', 'after_or_equal:start'],
            ]);
            $today = $now->startOfDay();
            $first = isset($data['start']) ? CarbonImmutable::parse($data['start'], $today->tzName)->startOfDay()
                : $today->subDays((int) ($data['days'] ?? 7) - 1);
            $last = isset($data['end']) ? CarbonImmutable::parse($data['end'], $today->tzName)->startOfDay() : $today;
            abort_if($last->greaterThan($today) || $last->greaterThanOrEqualTo($first->addDays(90)), 422, '日期范围应为过去 90 天以内的一段区间。');

            $utcToday = $now->setTimezone('UTC')->startOfDay();
            $result += [
                'traffic' => $this->traffic($today, $first, $last->addDay()),
                'managed_traffic' => $this->flowTraffic(
                    $data['start'] ?? $utcToday->subDays((int) ($data['days'] ?? 7) - 1)->toDateString(),
                    $data['end'] ?? $utcToday->toDateString(),
                ),
            ];
        }
        if ($scope !== 'traffic') {
            $result += $this->snapshot($connections, $now);
        }

        return new JsonResponse(['data' => $result], 200, ['Cache-Control' => 'no-store']);
    }

    private function snapshot(VasmaXConnectionController $connections, CarbonImmutable $now): array
    {
        $connection = $connections->inventory()['metrics'];
        return [
            'accounts' => $this->accounts($now->timestamp) + [
                'online' => $connection['online_users'], 'observed_online' => $connection['observed_users'],
            ],
            'devices' => $this->devices() + [
                'online' => $connection['online_devices'], 'observed_online' => $connection['observed_devices'],
            ],
            'nodes' => $this->nodes($now->timestamp),
            'online_connections' => [
                'count' => $connection['online_connections'], 'observed_count' => $connection['observed_connections'],
                'covered_nodes' => $connection['covered_nodes'], 'total_nodes' => $connection['total_nodes'],
                'measurement_status' => $connection['online_connections'] !== null ? 'observed'
                    : ($connection['covered_nodes'] ? 'partial' : 'unavailable'),
            ],
            'today_access_audit' => $this->todayAccessAudit($now->startOfDay()->timestamp, $now->timestamp),
        ];
    }

    private function flowTraffic(string $from, string $through): array
    {
        $days = DB::table('v2_vasmax_flow_domain_days')->whereBetween('day', [$from, $through])
            ->whereRaw('upload_bytes + download_bytes + uncertain_upload_bytes + uncertain_download_bytes > 0')
            ->selectRaw('day,
                CASE WHEN SUM(upload_bytes + download_bytes) > 0 THEN SUM(upload_bytes) END AS upload_bytes,
                CASE WHEN SUM(upload_bytes + download_bytes) > 0 THEN SUM(download_bytes) END AS download_bytes,
                SUM(uncertain_upload_bytes) + SUM(uncertain_download_bytes) AS uncertain_bytes,
                SUM(xray_endpoint_upload_bytes) AS xray_endpoint_upload_bytes,
                SUM(xray_endpoint_download_bytes) AS xray_endpoint_download_bytes,
                SUM(CASE WHEN core = ? THEN upload_bytes + download_bytes - xray_endpoint_upload_bytes - xray_endpoint_download_bytes END) AS xray_pipe_bytes', ['xray'])
            ->groupBy('day')->orderBy('day')->get();
        return ['from' => $from, 'through' => $through, 'measurement_basis' => 'core_adapter', 'rows' => $days];
    }

    private function accounts(int $now): array
    {
        $accountStates = User::query()->toBase()->selectRaw(<<<'SQL'
            CASE
                WHEN closed_at IS NOT NULL THEN 'closed'
                WHEN banned THEN 'banned'
                WHEN suspended_at IS NOT NULL THEN 'suspended'
                WHEN NOT is_admin AND NOT is_staff AND expired_at <= ? THEN 'expired'
                ELSE 'enabled'
            END AS account_state
            SQL, [$now]);

        $counts = User::query()->toBase()->fromSub($accountStates, 'account_states')
            ->selectRaw('account_state, COUNT(*) AS count')->groupBy('account_state')->pluck('count', 'account_state');

        $states = array_fill_keys(['enabled', 'expired', 'suspended', 'banned', 'closed'], 0);
        foreach ($counts as $state => $count) {
            $states[$state] = (int) $count;
        }

        return ['count' => array_sum($states), 'states' => $states];
    }

    private function devices(): array
    {
        $counts = VasmaXDevice::query()->toBase()->whereNull('deleted_at')
            ->selectRaw('COUNT(*) AS registered, SUM(CASE WHEN revoked_at IS NULL THEN 1 ELSE 0 END) AS enabled')
            ->first();
        $registered = (int) $counts->registered;
        $enabled = (int) $counts->enabled;

        return ['registered' => $registered, 'enabled' => $enabled, 'disabled' => $registered - $enabled];
    }

    private function nodes(int $now): array
    {
        $counts = VasmaXNodeCredential::query()->toBase()->whereNull('revoked_at')->whereNotNull('secret')
            ->selectRaw(<<<'SQL'
                COUNT(*) AS provisioned,
                SUM(CASE WHEN last_seen_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS fresh,
                SUM(CASE WHEN last_seen_at IS NULL THEN 1 ELSE 0 END) AS never_seen
                SQL, [$now - self::HEARTBEAT_FRESHNESS_SECONDS, $now])
            ->first();
        $provisioned = (int) $counts->provisioned;
        $fresh = (int) $counts->fresh;
        $neverSeen = (int) $counts->never_seen;

        return [
            'measurement_basis' => 'signed_node_heartbeat',
            'freshness_seconds' => self::HEARTBEAT_FRESHNESS_SECONDS,
            'provisioned' => $provisioned,
            'fresh' => $fresh,
            'stale' => $provisioned - $fresh - $neverSeen,
            'never_seen' => $neverSeen,
        ];
    }

    private function todayAccessAudit(int $start, int $end): array
    {
        $counts = VasmaXAccessEvent::query()->toBase()
            ->whereBetween('recorded_at', [$start, $end])
            ->selectRaw('COUNT(*) AS accepted_events, COUNT(DISTINCT domain) AS observed_domains')
            ->first();

        $events = (int) $counts->accepted_events;
        $collectors = VasmaXNodeCredential::query()->whereNull('revoked_at')
            ->where('last_seen_at', '>=', $end - self::HEARTBEAT_FRESHNESS_SECONDS)
            ->whereJsonContains('capabilities', 'xray_audit')->count();
        return [
            'active_collectors' => $collectors,
            'measurement_basis' => 'xray_access_events',
            'measurement_status' => $events ? 'recorded' : 'no_sample',
            'accepted_events' => $events ?: null,
            'observed_domains' => $events ? (int) $counts->observed_domains : null,
        ];
    }

    private function traffic(CarbonImmutable $today, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $samples = [];
        $legacy = StatServer::query()->toBase()->where('record_type', 'd')
            ->where('record_at', '>=', $start->timestamp)->where('record_at', '<', $end->timestamp)
            ->selectRaw('record_at, SUM(u) AS upload_bytes, SUM(d) AS download_bytes')
            ->groupBy('record_at')->get();

        foreach ($legacy as $row) {
            $day = $today->setTimestamp((int) $row->record_at)->toDateString();
            $samples[$day]['upload_bytes'] = ($samples[$day]['upload_bytes'] ?? 0) + (int) $row->upload_bytes;
            $samples[$day]['download_bytes'] = ($samples[$day]['download_bytes'] ?? 0) + (int) $row->download_bytes;
            $samples[$day]['legacy'] = true;
        }

        // Bind explicit local date boundaries to avoid a dependency on the database session timezone.
        $boundaries = [];
        $bindings = [];
        for ($date = $start; $date < $end; $date = $date->addDay()) {
            $boundaries[] = 'WHEN collected_at < ? THEN ?';
            $bindings[] = $date->addDay()->timestamp;
            $bindings[] = $date->toDateString();
        }
        $signed = DB::table('v2_vasmax_traffic_events')->where('collected_at', '>=', $start->timestamp)
            ->where('collected_at', '<', $end->timestamp)
            ->selectRaw('CASE ' . implode(' ', $boundaries) . ' END AS bucket, '
                . 'SUM(upload_bytes) AS upload_bytes, SUM(download_bytes) AS download_bytes, '
                . "SUM(CASE WHEN measurement_status = 'measured' THEN 0 ELSE 1 END) AS uncertain_events", $bindings)
            ->groupBy('bucket')->get();
        foreach ($signed as $row) {
            $samples[$row->bucket]['upload_bytes'] = ($samples[$row->bucket]['upload_bytes'] ?? 0) + (int) $row->upload_bytes;
            $samples[$row->bucket]['download_bytes'] = ($samples[$row->bucket]['download_bytes'] ?? 0) + (int) $row->download_bytes;
            $samples[$row->bucket]['uncertain_events'] = (int) $row->uncertain_events;
        }

        $trend = [];
        for ($date = $start; $date < $end; $date = $date->addDay()) {
            $day = $date->toDateString();
            $sample = $samples[$day] ?? null;
            $trend[] = [
                'date' => $day,
                'upload_bytes' => $sample['upload_bytes'] ?? null,
                'download_bytes' => $sample['download_bytes'] ?? null,
                'measurement_status' => $sample === null ? 'no_sample' : 'partial',
                'uncertain_events' => $sample['uncertain_events'] ?? null,
                'partial_day' => $date->equalTo($today),
            ];
        }

        return [
            'measurement_basis' => 'raw_node_bytes',
            'source' => 'legacy_daily_and_signed_traffic',
            'timezone' => $today->tzName,
            'days' => count($trend),
            'days_with_samples' => count($samples),
            'measurement_status' => $samples === [] ? 'no_sample' : 'partial',
            'upload_bytes' => $samples === [] ? null : array_sum(array_column($samples, 'upload_bytes')),
            'download_bytes' => $samples === [] ? null : array_sum(array_column($samples, 'download_bytes')),
            'trend' => $trend,
        ];
    }
}
