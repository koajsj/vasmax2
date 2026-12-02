<?php

namespace App\Console\Commands;

use App\Models\VasmaXAccessEvent;
use App\Services\VasmaX\FlowStatistics;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneVasmaXAccessEvents extends Command
{
    protected $signature = 'vasmax:audit-prune';
    protected $description = 'Delete retained VasmaX access events past their configured lifetime';

    public function handle(FlowStatistics $statistics): int
    {
        $cutoff = now()->timestamp - VasmaXAccessEvent::retentionSeconds();
        $deleted = 0;
        do {
            $ids = VasmaXAccessEvent::query()
                ->where('recorded_at', '<', $cutoff)
                ->orderBy('recorded_at')->orderBy('id')->limit(500)->pluck('id');
            if ($ids->isNotEmpty()) {
                $deleted += VasmaXAccessEvent::query()->whereKey($ids->all())->delete();
            }
        } while ($ids->count() === 500);

        $aggregateDays = max(60, min(3650, (int) admin_setting('vasmax_aggregate_retention_days', 365)));
        $cutoffDate = now('UTC')->subDays($aggregateDays);
        do {
            $ids = DB::table('v2_vasmax_traffic_periods')
                ->where(function ($query) use ($cutoffDate): void {
                    $query->whereRaw('LENGTH(period) = 10')->where('period', '<', $cutoffDate->toDateString());
                })->orWhere(function ($query) use ($cutoffDate): void {
                    $query->whereRaw('LENGTH(period) = 7')->where('period', '<', $cutoffDate->format('Y-m'));
                })->orderBy('id')->limit(500)->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table('v2_vasmax_traffic_periods')->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === 500);

        $retainedFrom = $statistics->domainRetainedFrom(now()->timestamp);
        do {
            $ids = DB::table('v2_vasmax_flow_domain_days')->where('day', '<', $retainedFrom)
                ->orderBy('day')->orderBy('id')->limit(500)->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table('v2_vasmax_flow_domain_days')->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === 500);

        $now = now();
        DB::table('v2_vasmax_live_connections')->where('reported_at', '<', $now->copy()->subDay()->timestamp)->delete();
        DB::table('v2_vasmax_disconnects')->where('expires_at', '<', $now->subDays(30)->timestamp)->delete();

        $this->info("Deleted {$deleted} expired VasmaX access events.");

        return self::SUCCESS;
    }
}
