<?php

namespace App\Services\VasmaX;

use App\Models\Server;
use App\Models\StatServer;
use App\Models\VasmaXNodeCredential;
use Illuminate\Support\Facades\DB;

final class TrafficCutover
{
    public static function pending(?VasmaXNodeCredential $node, Server $server): bool
    {
        return $node?->flow_journal_from === null && (
            $node?->signed_traffic_at !== null
            || self::legacyReceipts($server)->exists()
            || self::lastSignedSample($server) !== null
            || self::hasLegacyStatistics($server)
        );
    }

    /** Called under the signed credential and server row locks. */
    public static function requireReady(VasmaXNodeCredential $node, Server $server, int $now): void
    {
        abort_if(self::pending($node, $server), 409, 'TRAFFIC_CUTOVER_NEEDS_RECONCILIATION');
        if ($node->flow_journal_from === null) {
            // Only a new accounting scope without recorded history can start implicitly.
            $node->flow_journal_from = 1;
            $node->signed_traffic_at ??= $now;
            $node->saveOrFail();
        }
    }

    public static function confirm(int $serverId, int $cutoff, ?string $legacyPayload): void
    {
        DB::transaction(function () use ($serverId, $cutoff, $legacyPayload): void {
            $node = VasmaXNodeCredential::query()->whereKey($serverId)->whereNull('revoked_at')->lockForUpdate()->firstOrFail();
            $server = Server::query()->lockForUpdate()->findOrFail($serverId);
            abort_unless((!$server->show || $server->vasmax_drained_at !== null) && $node->flow_journal_from === null,
                409, '先停止旧写入方并排空节点，已有切换标记不得覆盖。');
            $last = self::legacyReceipts($server)->orderByDesc('batch_sequence')->first();
            $signedAt = self::lastSignedSample($server);
            $sampleEnd = 0;
            $legacyUpperBound = 0;
            if ($last !== null) {
                abort_unless($legacyPayload !== null && hash_equals($last->payload_hash, hash('sha256', $legacyPayload)),
                    409, '缺少与面板最后一个兼容批次匹配的原始采样证据，继续待对账。');
                $batch = json_decode($legacyPayload, true, 16, JSON_THROW_ON_ERROR);
                $sampleEnd = (int) ($batch['events'][0]['collected_at'] ?? 0);
                abort_unless(($batch['batch_id'] ?? null) === $last->batch_id
                    && ($batch['batch_sequence'] ?? null) === (int) $last->batch_sequence && $sampleEnd > 0,
                    409, '兼容批次或采样终点不匹配，继续待对账。');
                // Compatibility batches are ordered by sequence, not sample time.
                // Old receipts do not store the sampling timestamp. The latest
                // receive time + ingestion clock allowance conservatively covers
                // earlier accepted batches; it is not a measured sample end.
                $lastReceivedAt = (int) self::legacyReceipts($server)->max('received_at');
                abort_unless($lastReceivedAt > 0, 409, '兼容收据缺少接收时间，继续待对账。');
                $legacyUpperBound = $lastReceivedAt + LegacyTrafficLedger::MAX_FUTURE_SAMPLE_SECONDS;
            } else {
                abort_if($legacyPayload !== null, 409, '面板没有相应的兼容批次。');
            }
            abort_if($last === null && (self::hasLegacyStatistics($server)
                || ($signedAt === null && $node->signed_traffic_at !== null)),
                409, '历史记录缺少可核对采样终点，继续待对账。');
            abort_unless($cutoff > max($sampleEnd, $legacyUpperBound, (int) $signedAt) && $cutoff <= time(),
                409, '切换时间必须晚于已核对的采样终点和兼容收据时钟保护边界，且不能在未来。');

            // This also closes every old ingestion path under the same lock.
            $node->flow_journal_from = $cutoff;
            $node->signed_traffic_at ??= time();
            $node->saveOrFail();
        }, 3);
    }

    private static function legacyReceipts(Server $server)
    {
        return DB::table('v2_vasmax_legacy_traffic_receipts')->where('server_id', $server->id);
    }

    private static function lastSignedSample(Server $server): ?int
    {
        $last = DB::table('v2_vasmax_traffic_events')->where('server_id', $server->id)->max('collected_at');
        return $last === null ? null : (int) $last;
    }

    private static function hasLegacyStatistics(Server $server): bool
    {
        // Old keys may refer to a retired node using the same ID; treat that
        // ambiguity as reconciliation work as well.
        return StatServer::query()->where('server_id', $server->id)->exists();
    }
}
