<?php

namespace App\Services\VasmaX;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

final class PeriodUsage
{
    public const TABLE = 'v2_vasmax_traffic_periods';

    private array $rows = [];
    private array $unknown = [];

    /** Collect under the same account locks and transaction as the receipt and total counters. */
    public function sample(int $userId, int $start, int $end, int $upload, int $download, bool $measured): void
    {
        if ($upload === 0 && $download === 0) {
            return;
        }

        foreach (['Y-m-d', 'Y-m'] as $format) {
            $first = gmdate($format, $start);
            $last = gmdate($format, $end);
            if ($measured && $first === $last) {
                $this->add($userId, $last, $upload, $download, 0);
                continue;
            }

            // Keep each range until flush, without assigning bytes to any bucket.
            $key = $userId . '|' . $first . '|' . $last;
            $this->unknown[$key] ??= ['user_id' => $userId, 'first' => $first, 'last' => $last, 'events' => 0];
            ++$this->unknown[$key]['events'];
        }
    }

    public function add(int $userId, string $period, int $upload, int $download, int $uncertain): void
    {
        $key = $userId . '|' . $period;
        $this->rows[$key] ??= ['user_id' => $userId, 'period' => $period, 'upload_bytes' => 0, 'download_bytes' => 0,
            'uncertain_events' => 0];
        $this->rows[$key]['upload_bytes'] += $upload;
        $this->rows[$key]['download_bytes'] += $download;
        $this->rows[$key]['uncertain_events'] += $uncertain;
    }

    public function record(int $now): void
    {
        $keyColumns = ['user_id' => true, 'period' => true];
        foreach (array_chunk($this->rows, 100) as $batch) {
            $keys = array_map(fn (array $row) => array_intersect_key($row, $keyColumns), $batch);
            DB::table(self::TABLE)->insertOrIgnore($keys);
            foreach ($batch as $index => $row) {
                DB::table(self::TABLE)->where($keys[$index])->incrementEach(array_diff_key($row, $keyColumns));
            }
        }
        $this->recordUnattributed($now);
    }

    private function recordUnattributed(int $now): void
    {
        if ($this->unknown === []) {
            return;
        }

        $retainedFrom = app(FlowStatistics::class)->aggregateRetainedFrom($now);
        foreach ($this->unknown as $range) {
            $monthly = strlen($range['first']) === 7;
            $first = max($range['first'], $monthly ? substr($retainedFrom, 0, 7) : $retainedFrom);
            if ($first > $range['last']) {
                continue;
            }
            $format = $monthly ? 'Y-m' : 'Y-m-d';
            $step = $monthly ? '+1 month' : '+1 day';
            $date = new DateTimeImmutable($first . ($monthly ? '-01' : '') . 'T00:00:00Z');
            $batch = [];
            for ($period = $first; $period <= $range['last']; $period = $date->format($format)) {
                $batch[] = $period;
                if (count($batch) === 100 || $period === $range['last']) {
                    DB::table(self::TABLE)->insertOrIgnore(array_map(
                        fn (string $value): array => ['user_id' => $range['user_id'], 'period' => $value],
                        $batch
                    ));
                    DB::table(self::TABLE)->where('user_id', $range['user_id'])->whereIn('period', $batch)
                        ->increment('unattributed_events', $range['events']);
                    $batch = [];
                }
                $date = $date->modify($step);
            }
        }
    }
}
