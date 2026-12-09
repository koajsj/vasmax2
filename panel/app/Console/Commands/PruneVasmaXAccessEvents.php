<?php

namespace App\Console\Commands;

use App\Models\VasmaXAccessEvent;
use App\Services\VasmaX\FlowConnectionHistory;
use App\Services\VasmaX\FlowStatistics;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneVasmaXAccessEvents extends Command
{
    protected $signature = 'vasmax:audit-prune';
    protected $description = 'Prune expired VasmaX audit and flow history';

    public function handle(FlowStatistics $statistics, FlowConnectionHistory $history): int
    {
        $now = now('UTC');
        $cutoff = $now->timestamp - VasmaXAccessEvent::retentionSeconds();
        $deleted = 0;
        do {
            $ids = VasmaXAccessEvent::query()
                ->where('recorded_at', '<', $cutoff)
                ->orderBy('recorded_at')->orderBy('id')->limit(500)->pluck('id');
            if ($ids->isNotEmpty()) {
                $deleted += VasmaXAccessEvent::query()->whereKey($ids->all())->delete();
            }
        } while ($ids->count() === 500);

        $cutoffDate = $statistics->aggregateRetainedFrom($now->timestamp);
        do {
            $ids = DB::table('v2_vasmax_traffic_periods')
                ->where(function ($query) use ($cutoffDate): void {
                    $query->whereRaw('LENGTH(period) = 10')->where('period', '<', $cutoffDate);
                })->orWhere(function ($query) use ($cutoffDate): void {
                    $query->whereRaw('LENGTH(period) = 7')->where('period', '<', substr($cutoffDate, 0, 7));
                })->orderBy('id')->limit(500)->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table('v2_vasmax_traffic_periods')->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === 500);

        $retainedFrom = $statistics->domainRetainedFrom($now->timestamp);
        do {
            $ids = DB::table('v2_vasmax_flow_domain_days')->where('day', '<', $retainedFrom)
                ->orderBy('day')->orderBy('id')->limit(500)->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table('v2_vasmax_flow_domain_days')->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === 500);

        $prunedConnections = $history->prune($cutoff);
        $prunedDevicePeriods = $statistics->pruneDevicePeriods($cutoffDate);
        DB::table('v2_vasmax_live_connections')->where('reported_at', '<', $now->copy()->subDay()->timestamp)->delete();
        DB::table('v2_vasmax_disconnects')->where('expires_at', '<', $now->subDays(30)->timestamp)->delete();

        $this->info("Deleted {$deleted} expired access events and {$prunedDevicePeriods} device periods. Compacted {$prunedConnections} terminal connections.");

        return self::SUCCESS;
    }
}
