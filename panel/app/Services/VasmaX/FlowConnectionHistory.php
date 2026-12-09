<?php

namespace App\Services\VasmaX;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class FlowConnectionHistory
{
    private const CONNECTIONS = 'v2_vasmax_flow_connections';
    private const CLOSED_IDS = 'v2_vasmax_flow_closed_ids';
    private const ACTIVITY = 'v2_vasmax_flow_activity';
    private const BATCH_SIZE = 250;

    public function archivedIds(int $journalRowId, array $openingIds): array
    {
        if ($openingIds === []) {
            return [];
        }

        return DB::table(self::CLOSED_IDS)->where('journal_row_id', $journalRowId)
            ->whereIn('connection_id', $openingIds)->pluck('connection_id')->flip()->all();
    }

    public function activity(int $userId, ?array $deviceIds = null): Builder
    {
        $live = DB::table(self::CONNECTIONS)->where('user_id', $userId);
        $archived = DB::table(self::ACTIVITY)->where('user_id', $userId);
        foreach ([$live, $archived] as $query) {
            $query->selectRaw('MAX(last_observed_at) AS last_observed_at');
            if ($deviceIds !== null) {
                $query->addSelect('device_id')->whereIn('device_id', $deviceIds)->groupBy('device_id');
            }
        }

        return DB::query()->fromSub($live->unionAll($archived), 'flow_activity');
    }

    public function prune(int $cutoff): int
    {
        $deleted = 0;
        foreach (['closed', 'lost'] as $status) {
            for ($batch = 0; $batch < 20; $batch++) {
                $count = DB::transaction(fn (): int => $this->pruneBatch($status, $cutoff), 3);
                $deleted += $count;
                if ($count < self::BATCH_SIZE) {
                    break;
                }
            }
        }
        return $deleted;
    }

    private function pruneBatch(string $status, int $cutoff): int
    {
        $rows = DB::table(self::CONNECTIONS)->where('status', $status)
            ->where('ended_at', '<', $cutoff)->where('last_observed_at', '<', $cutoff)
            ->orderBy('ended_at')->orderBy('journal_row_id')->orderBy('connection_id')
            ->limit(self::BATCH_SIZE)->lockForUpdate()->get();
        if ($rows->isEmpty()) {
            return 0;
        }

        $activity = [];
        $identities = [];
        foreach ($rows as $row) {
            $deviceId = $row->device_id ?? '';
            $key = $row->user_id . '|' . $deviceId;
            $activity[$key] ??= ['user_id' => $row->user_id, 'device_id' => $deviceId, 'last_observed_at' => 0];
            $activity[$key]['last_observed_at'] = max($activity[$key]['last_observed_at'], (int) $row->last_observed_at);
            $identities[] = ['journal_row_id' => $row->journal_row_id, 'connection_id' => $row->connection_id];
        }
        // Preserve both the opening identity and its latest activity before deleting details.
        DB::table(self::CLOSED_IDS)->insert($identities);
        ksort($activity);
        DB::table(self::ACTIVITY)->upsert(array_values($activity), ['user_id', 'device_id'], ['user_id']);
        foreach ($activity as $row) {
            $seenAt = $row['last_observed_at'];
            unset($row['last_observed_at']);
            DB::table(self::ACTIVITY)->where($row)->where('last_observed_at', '<', $seenAt)
                ->update(['last_observed_at' => $seenAt]);
        }

        return DB::table(self::CONNECTIONS)->where(function (Builder $query) use ($identities): void {
            foreach ($identities as $identity) {
                $query->orWhere(fn (Builder $row) => $row->where($identity));
            }
        })->delete();
    }
}
