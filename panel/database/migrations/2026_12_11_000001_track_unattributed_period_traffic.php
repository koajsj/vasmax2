<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $periods = 'v2_vasmax_traffic_periods';
        if (!Schema::hasColumn($periods, 'unattributed_events')) {
            Schema::table($periods, function (Blueprint $table): void {
                $table->unsignedBigInteger('unattributed_events')->default(0);
            });
        }

        $now = time();
        foreach (['Y-m-d', 'Y-m'] as $format) {
            $period = gmdate($format, $now);
            $start = strtotime($period . (strlen($period) === 7 ? '-01' : '') . 'T00:00:00Z');
            // Historical daily statistics only carry a local bucket. Mark possible
            // overlap, including an adjacent local date, without backfilling bytes.
            DB::table('v2_user')->select('id')->chunkById(500, function ($users) use ($periods, $period, $start): void {
                $ids = $users->pluck('id')->all();
                $historic = DB::table('v2_stat_user')->whereIntegerInRaw('user_id', $ids)
                    ->where('record_at', '>=', $start - 86400)
                    ->where(fn ($query) => $query->where('u', '>', 0)->orWhere('d', '>', 0))->select('user_id');
                $ambiguous = DB::table('v2_vasmax_traffic_events')->whereIntegerInRaw('user_id', $ids)
                    ->where('collected_at', '>=', $start)->where('measurement_status', 'period_uncertain')->select('user_id');
                $rows = $historic->union($ambiguous)->pluck('user_id')->map(fn ($id) => [
                    'user_id' => $id, 'period' => $period, 'unattributed_events' => 1,
                ])->all();
                if ($rows !== []) {
                    DB::transaction(function () use ($periods, $rows, $period): void {
                        DB::table($periods)->insertOrIgnore($rows);
                        DB::table($periods)->where('period', $period)->where('unattributed_events', 0)
                            ->whereIntegerInRaw('user_id', array_column($rows, 'user_id'))->update(['unattributed_events' => 1]);
                    }, 3);
                }
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a paired backup before downgrading period traffic attribution.');
    }
};
