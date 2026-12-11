<?php

namespace App\Services\VasmaX;

use Illuminate\Support\Facades\DB;

final class PeriodUsage
{
    public const TABLE = 'v2_vasmax_traffic_periods';

    /** Collect under the same account locks and transaction as the receipt and total counters. */
    public static function sample(array &$rows, int $userId, ?int $start, int $end, int $receivedAt, int $upload, int $download): void
    {
        if ($upload === 0 && $download === 0) {
            return;
        }

        foreach (['Y-m-d', 'Y-m'] as $format) {
            $period = gmdate($format, $end);
            if ($start !== null && gmdate($format, $start) === $period) {
                self::add($rows, $userId, $period, $upload, $download, 0, 0);
                continue;
            }

            // An interval spanning a boundary cannot be split. Track coverage
            // for the current buckets without assigning bytes to either side.
            $current = gmdate($format, $receivedAt);
            if ($period >= $current && ($start === null || gmdate($format, $start) <= $current)) {
                self::add($rows, $userId, $current, 0, 0, 0, 1);
            }
            // Retain the uncertainty on a dated sample's endpoints as well.
            if ($start !== null) {
                foreach (array_unique([gmdate($format, $start), $period]) as $boundary) {
                    if ($boundary !== $current) {
                        self::add($rows, $userId, $boundary, 0, 0, 0, 1);
                    }
                }
            }
        }
    }

    public static function add(array &$rows, int $userId, string $period, int $upload, int $download, int $uncertain, int $unattributed): void
    {
        $key = $userId . '|' . $period;
        $rows[$key] ??= ['user_id' => $userId, 'period' => $period, 'upload_bytes' => 0, 'download_bytes' => 0,
            'uncertain_events' => 0, 'unattributed_events' => 0];
        $rows[$key]['upload_bytes'] += $upload;
        $rows[$key]['download_bytes'] += $download;
        $rows[$key]['uncertain_events'] += $uncertain;
        $rows[$key]['unattributed_events'] += $unattributed;
    }

    public static function record(array $rows): void
    {
        $keyColumns = ['user_id' => true, 'period' => true];
        foreach (array_chunk($rows, 100) as $batch) {
            $keys = array_map(fn (array $row) => array_intersect_key($row, $keyColumns), $batch);
            DB::table(self::TABLE)->insertOrIgnore($keys);
            foreach ($batch as $index => $row) {
                DB::table(self::TABLE)->where($keys[$index])->incrementEach(array_diff_key($row, $keyColumns));
            }
        }
    }
}
