<?php

namespace App\Services\VasmaX;

use App\Models\VasmaXAccessEvent;
use App\Models\VasmaXDevice;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class FlowStatistics
{
    private const COUNTERS = [
        'upload_bytes', 'download_bytes', 'uncertain_upload_bytes', 'uncertain_download_bytes', 'xray_endpoint_upload_bytes', 'xray_endpoint_download_bytes',
    ];

    public function domainRetainedFrom(int $now): string
    {
        // Keep whole UTC dates, with today as the last date of the configured window.
        return gmdate('Y-m-d', $now - VasmaXAccessEvent::retentionSeconds() + 86400);
    }

    public function aggregateRetentionDays(): int
    {
        return max(60, min(3650, (int) admin_setting('vasmax_aggregate_retention_days', 365)));
    }

    public function aggregateRetainedFrom(int $now): string
    {
        return gmdate('Y-m-d', $now - $this->aggregateRetentionDays() * 86400);
    }

    public function record(int $serverId, string $core, array $events, int $now): void
    {
        $devices = [];
        $domains = [];
        $retainedFrom = $this->domainRetainedFrom($now);
        $deviceDayFrom = $this->aggregateRetainedFrom($now);
        $deviceMonthFrom = substr($deviceDayFrom, 0, 7);
        foreach ($events as $event) {
            $day = gmdate('Y-m-d', $event['recorded_at']);
            if ($event['bytes'] === 0 || !in_array($event['kind'], ['transfer', 'uncertain'], true)) {
                continue;
            }
            $counter = ($event['kind'] === 'uncertain' ? 'uncertain_' : '') . $event['direction'] . '_bytes';
            $endpointCounter = $event['kind'] === 'transfer' && ($event['endpoint_write'] ?? false)
                ? 'xray_endpoint_' . $event['direction'] . '_bytes' : null;
            if ($event['device_id'] !== null) {
                $month = substr($day, 0, 7);
                $periods = ['total'];
                if ($day >= $deviceDayFrom) {
                    $periods[] = $day;
                }
                if ($month >= $deviceMonthFrom) {
                    $periods[] = $month;
                }
                foreach ($periods as $period) {
                    $key = ['user_id' => $event['user_id'], 'device_id' => $event['device_id'], 'period' => $period];
                    $this->add($devices, implode('|', $key), $key, $counter, $event['bytes'], $endpointCounter);
                }
            }

            if ($day >= $retainedFrom) {
                $key = [
                    'day' => $day, 'server_id' => $serverId, 'core' => $core, 'user_id' => $event['user_id'],
                    'device_id' => $event['device_id'] ?? '', 'domain' => $event['domain'] ?? '',
                ];
                $id = hash('sha256', implode('|', $key));
                $this->add($domains, $id, ['bucket_id' => $id] + $key, $counter, $event['bytes'], $endpointCounter);
            }
        }
        $this->increment('v2_vasmax_flow_device_periods', $devices);
        $this->increment('v2_vasmax_flow_domain_days', $domains);
    }

    public function pruneDevicePeriods(string $dayFrom): int
    {
        $deleted = 0;
        $table = DB::table('v2_vasmax_flow_device_periods');
        foreach ([10 => $dayFrom, 7 => substr($dayFrom, 0, 7)] as $length => $from) {
            for ($batch = 0; $batch < 20; $batch++) {
                $keys = (clone $table)->where('period', '<', $from)->whereRaw('LENGTH(period) = ?', [$length])
                    ->orderBy('period')->orderBy('user_id')->orderBy('device_id')
                    ->limit(250)->get(['user_id', 'device_id', 'period']);
                if ($keys->isEmpty()) {
                    break;
                }
                $deleted += (clone $table)->where(function (Builder $query) use ($keys): void {
                    foreach ($keys as $key) {
                        $query->orWhere(fn (Builder $row) => $row->where((array) $key));
                    }
                })->delete();
                if ($keys->count() < 250) {
                    break;
                }
            }
        }
        return $deleted;
    }

    public function devices(int $userId, int $now, ?string $deviceId = null, ?array $deviceIds = null): array
    {
        $periods = ['daily' => gmdate('Y-m-d', $now), 'monthly' => gmdate('Y-m', $now), 'total' => 'total'];
        $query = VasmaXDevice::query()->where('user_id', $userId);
        if ($deviceId !== null) {
            $devices = collect([$query->findOrFail($deviceId, ['id'])->id]);
        } else {
            $query->whereNull('deleted_at');
            if ($deviceIds !== null) {
                $query->whereIn('id', $deviceIds);
            }
            $devices = $query->orderBy('id')->pluck('id');
        }
        $rollups = DB::table('v2_vasmax_flow_device_periods')->where('user_id', $userId)
            ->whereIn('device_id', $devices)->whereIn('period', $periods)->get()->groupBy('device_id');

        $data = [];
        foreach ($devices as $id) {
            $buckets = isset($rollups[$id]) ? $rollups[$id]->keyBy('period') : collect();
            $row = ['device_id' => $id];
            foreach ($periods as $key => $period) {
                $bucket = $buckets->get($period);
                $row[$key] = $this->bucket($bucket);
            }
            $data[] = $row;
        }
        return [
            'timezone' => 'UTC',
            'measurement_basis' => 'core_adapter',
            'daily_period' => $periods['daily'],
            'monthly_period' => $periods['monthly'],
            'devices' => $data,
        ];
    }

    public function domains(array $filters, int $now): array
    {
        $period = $filters['period'] ?? 'daily';
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 50);
        $through = $filters['period_to'] ?? gmdate('Y-m-d', $now);
        $retainedFrom = $this->domainRetainedFrom($now);
        $from = match ($period) {
            'daily' => $through,
            'monthly' => max(substr($through, 0, 7) . '-01', $retainedFrom),
            default => $retainedFrom,
        };
        $base = DB::table('v2_vasmax_flow_domain_days')->whereBetween('day', [max($from, $retainedFrom), $through])
            ->whereRaw('upload_bytes + download_bytes + uncertain_upload_bytes + uncertain_download_bytes > 0');
        foreach (['server_id', 'core', 'user_id', 'device_id'] as $column) {
            if (isset($filters[$column])) {
                $base->where($column, $filters[$column]);
            }
        }

        $totals = $this->sumCounters(clone $base)
            ->selectRaw("CASE WHEN domain = '' THEN 0 ELSE 1 END AS attributed")
            ->groupBy('attributed')->get()->keyBy('attributed');
        $knownQuery = $base->where('domain', '<>', '');
        $rows = $this->sumCounters($knownQuery->select('domain'))
            ->groupBy('domain')->orderByRaw('SUM(upload_bytes) + SUM(download_bytes) DESC')->orderBy('domain')
            ->offset(($page - 1) * $perPage)->limit($perPage + 1)->get();

        return [
            'timezone' => 'UTC', 'period' => $period, 'period_from' => $from, 'period_to' => $through,
            'retained_from' => $retainedFrom,
            'measurement_status' => $totals->isNotEmpty() ? 'observed' : 'unavailable',
            'measurement_basis' => 'core_adapter',
            'known' => $this->bucket($totals->get(1)),
            'unknown' => $this->bucket($totals->get(0)),
            'rows' => $rows->take($perPage)->map(fn ($row): array => ['domain' => $row->domain] + $this->bucket($row))->all(),
            'has_more' => $rows->count() > $perPage,
        ];
    }

    private function add(array &$buckets, string $id, array $key, string $counter, int $bytes, ?string $endpointCounter): void
    {
        $buckets[$id] ??= ['key' => $key, 'counters' => []];
        $counters = &$buckets[$id]['counters'];
        $counters[$counter] = ($counters[$counter] ?? 0) + $bytes;
        if ($endpointCounter !== null) {
            $counters[$endpointCounter] = ($counters[$endpointCounter] ?? 0) + $bytes;
        }
    }

    private function increment(string $table, array $buckets): void
    {
        $query = DB::table($table);
        foreach (array_chunk(array_column($buckets, 'key'), 100) as $keys) {
            $query->insertOrIgnore($keys);
        }
        foreach ($buckets as $bucket) {
            if ($bucket['counters'] !== []) {
                (clone $query)->where($bucket['key'])->incrementEach($bucket['counters']);
            }
        }
    }

    private function sumCounters(Builder $query): Builder
    {
        foreach (self::COUNTERS as $column) {
            $query->selectRaw("COALESCE(SUM({$column}), 0) AS {$column}");
        }
        return $query;
    }

    private function bucket(?object $row): array
    {
        $observed = $row !== null && ((string) $row->upload_bytes !== '0' || (string) $row->download_bytes !== '0');
        $uncertain = $row !== null && ((string) $row->uncertain_upload_bytes !== '0' || (string) $row->uncertain_download_bytes !== '0');
        if (!$observed && !$uncertain) {
            return array_fill_keys(self::COUNTERS, null) + ['measurement_status' => 'unavailable'];
        }

        return [
            'upload_bytes' => $observed ? (string) $row->upload_bytes : null,
            'download_bytes' => $observed ? (string) $row->download_bytes : null,
            'uncertain_upload_bytes' => (string) $row->uncertain_upload_bytes,
            'uncertain_download_bytes' => (string) $row->uncertain_download_bytes,
            'xray_endpoint_upload_bytes' => $observed ? (string) $row->xray_endpoint_upload_bytes : null,
            'xray_endpoint_download_bytes' => $observed ? (string) $row->xray_endpoint_download_bytes : null,
            'measurement_status' => $observed ? 'observed' : 'uncertain',
        ];
    }
}
