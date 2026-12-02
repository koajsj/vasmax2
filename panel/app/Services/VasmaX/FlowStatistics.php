<?php

namespace App\Services\VasmaX;

use App\Models\VasmaXAccessEvent;
use App\Models\VasmaXDevice;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class FlowStatistics
{
    private const COUNTERS = ['upload_bytes', 'download_bytes', 'uncertain_upload_bytes', 'uncertain_download_bytes'];

    public function domainRetainedFrom(int $now): string
    {
        // Keep whole UTC dates, with today as the last date of the configured window.
        return gmdate('Y-m-d', $now - VasmaXAccessEvent::retentionSeconds() + 86400);
    }

    public function record(int $serverId, string $core, array $events, string $retainedFrom): void
    {
        $devices = [];
        $domains = [];
        foreach ($events as $event) {
            $day = gmdate('Y-m-d', $event['recorded_at']);
            $metered = in_array($event['kind'], ['transfer', 'uncertain'], true);
            $counter = $metered ? ($event['kind'] === 'uncertain' ? 'uncertain_' : '') . $event['direction'] . '_bytes' : null;
            if ($event['device_id'] !== null) {
                foreach ([$day, substr($day, 0, 7), 'total'] as $period) {
                    $key = ['user_id' => $event['user_id'], 'device_id' => $event['device_id'], 'period' => $period];
                    $this->add($devices, implode('|', $key), $key, $counter, $event['bytes']);
                }
            }

            if ($metered && $day >= $retainedFrom) {
                $key = [
                    'day' => $day, 'server_id' => $serverId, 'core' => $core, 'user_id' => $event['user_id'],
                    'device_id' => $event['device_id'] ?? '', 'domain' => $event['domain'] ?? '',
                ];
                $id = hash('sha256', implode('|', $key));
                $this->add($domains, $id, ['bucket_id' => $id] + $key, $counter, $event['bytes']);
            }
        }
        $this->increment('v2_vasmax_flow_device_periods', $devices);
        $this->increment('v2_vasmax_flow_domain_days', $domains);
    }

    public function devices(int $userId, int $now, ?string $deviceId = null): array
    {
        $periods = ['daily' => gmdate('Y-m-d', $now), 'monthly' => gmdate('Y-m', $now), 'total' => 'total'];
        $query = VasmaXDevice::query()->where('user_id', $userId);
        $devices = $deviceId === null ? $query->whereNull('deleted_at')->orderBy('id')->pluck('id')
            : collect([$query->findOrFail($deviceId, ['id'])->id]);
        $rollups = DB::table('v2_vasmax_flow_device_periods')->where('user_id', $userId)
            ->whereIn('device_id', $devices)->whereIn('period', $periods)->get()->groupBy('device_id');

        $data = [];
        foreach ($devices as $id) {
            $buckets = isset($rollups[$id]) ? $rollups[$id]->keyBy('period') : collect();
            $row = ['device_id' => $id];
            foreach ($periods as $key => $period) {
                $bucket = $buckets->get($period);
                $row[$key] = $this->counters($bucket, null) + [
                    'measurement_status' => $bucket === null ? 'unavailable' : 'observed',
                ];
            }
            $data[] = $row;
        }
        return [
            'timezone' => 'UTC',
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
        $today = gmdate('Y-m-d', $now);
        $retainedFrom = $this->domainRetainedFrom($now);
        $from = match ($period) {
            'daily' => $today,
            'monthly' => max(gmdate('Y-m-01', $now), $retainedFrom),
            default => $retainedFrom,
        };
        $base = DB::table('v2_vasmax_flow_domain_days')->whereBetween('day', [$from, $today]);
        foreach (['server_id', 'core', 'user_id', 'device_id'] as $column) {
            if (isset($filters[$column])) {
                $base->where($column, $filters[$column]);
            }
        }

        $knownQuery = (clone $base)->where('domain', '<>', '');
        $known = $this->sumCounters(clone $knownQuery)->selectRaw('COUNT(*) AS bucket_count')->first();
        $unknown = $this->sumCounters((clone $base)->where('domain', ''))->selectRaw('COUNT(*) AS bucket_count')->first();
        $rows = $this->sumCounters($knownQuery->select('domain'))
            ->groupBy('domain')->orderByRaw('SUM(upload_bytes) + SUM(download_bytes) DESC')->orderBy('domain')
            ->offset(($page - 1) * $perPage)->limit($perPage + 1)->get();

        return [
            'timezone' => 'UTC', 'period' => $period, 'period_from' => $from, 'retained_from' => $retainedFrom,
            'measurement_status' => ($known->bucket_count || $unknown->bucket_count) ? 'observed' : 'unavailable',
            'known' => $this->counters($known->bucket_count ? $known : null, null),
            'unknown' => $this->counters($unknown->bucket_count ? $unknown : null, null),
            'rows' => $rows->take($perPage)->map(fn ($row): array => ['domain' => $row->domain] + $this->counters($row))->all(),
            'has_more' => $rows->count() > $perPage,
        ];
    }

    private function add(array &$buckets, string $id, array $key, ?string $counter, int $bytes): void
    {
        $buckets[$id] ??= ['key' => $key, 'counters' => []];
        if ($counter !== null && $bytes > 0) {
            $buckets[$id]['counters'][$counter] ??= 0;
            $buckets[$id]['counters'][$counter] += $bytes;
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

    private function counters(?object $row, ?string $default = '0'): array
    {
        $values = [];
        foreach (self::COUNTERS as $column) {
            $values[$column] = $row === null ? $default : (string) $row->{$column};
        }
        return $values;
    }
}
