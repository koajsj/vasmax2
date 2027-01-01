<?php

namespace App\Services\VasmaX;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Models\VasmaXNodeCredential;
use App\Services\SubscriptionCatalog;
use Illuminate\Support\Facades\DB;

final class DeviceTelemetry
{
    /** @param list<VasmaXDevice> $devices Devices owned by the same account. */
    public function forDevices(array $devices, bool $includeNodes = false, bool $includePeer = false): array
    {
        if ($devices === []) {
            return [];
        }

        $user = User::findOrFail($devices[0]->user_id);
        $active = app(SubscriptionCatalog::class)->status($user) === 'active';
        $serverCores = $active ? Server::inGroup((int) $user->group_id)->whereNull('vasmax_drained_at')
            ->get(['id', 'type', 'protocol_settings'])->filter(fn (Server $node): bool =>
                AccountPolicy::permits($user, $node) && AccountPolicy::supportsDevice(AccountPolicy::protocol($node)))
            ->mapWithKeys(fn (Server $node) => [(int) $node->id => FlowPolicy::requiredCore($node)])->all() : [];
        $serverIds = array_keys($serverCores);
        $ids = array_map(fn (VasmaXDevice $device) => $device->id, $devices);
        $receipts = DB::table('v2_vasmax_node_device_apply')->whereIn('device_id', $ids)->get()->groupBy('device_id');
        $related = array_unique(array_merge($serverIds, $receipts->flatten(1)->pluck('server_id')->all()));
        $nodes = VasmaXNodeCredential::query()->whereIn('server_id', $related)->whereNull('revoked_at')
            ->get(['server_id', 'last_seen_at', 'flow_journal_from', 'capabilities'])->keyBy('server_id');
        $now = time();
        $strict = FlowPolicy::requiresManagedFlow($user);
        $leases = FlowPolicy::subjectReceipts($user, $now, ['', ...$ids])
            ->get(['state.server_id', 'state.core', 'lease.subject'])->groupBy('server_id')
            ->map(fn ($rows) => $rows->pluck('core', 'subject'));

        $traffic = DB::table('v2_vasmax_traffic_events')->whereIn('device_id', $ids)->where('user_id', $user->id)
            ->selectRaw('device_id, SUM(upload_bytes) AS upload_bytes, SUM(download_bytes) AS download_bytes, MAX(collected_at) AS last_traffic_at')
            ->groupBy('device_id')->get()->keyBy('device_id');

        $flow = app(FlowConnectionHistory::class)->activity((int) $user->id, $ids)
            ->groupBy('device_id')->selectRaw('device_id, MAX(last_observed_at) AS last_observed_at')
            ->get()->keyBy('device_id');
        $peers = $includePeer ? DB::table('v2_vasmax_device_peer')->where('user_id', $user->id)
            ->where('observed_at', '>', time() - 86400)->whereIn('device_id', $ids)
            ->pluck('peer_ip', 'device_id') : collect();
        return array_map(function (VasmaXDevice $device) use ($serverIds, $serverCores, $receipts, $nodes, $traffic, $flow, $peers, $now, $strict, $leases, $includeNodes): array {
            $appliedRows = $receipts->get($device->id, collect())->keyBy('server_id');
            $allowed = $device->deleted_at === null && $device->revoked_at === null;
            $targets = array_unique(array_merge($allowed ? $serverIds : [], $appliedRows->keys()->all()));
            $statuses = [];
            foreach ($targets as $serverId) {
                $node = $nodes->get($serverId);
                $receipt = $appliedRows->get($serverId);
                $managed = $node?->flow_journal_from !== null;
                $enabled = $allowed && isset($serverCores[$serverId]) && (!$strict || ($managed && FlowPolicy::supportsBoundLease($node)));
                $subjects = $leases->get($serverId);
                $matches = $receipt && (bool) $receipt->desired_enabled === $enabled
                    && (!$enabled || (int) $receipt->credential_version === $device->credential_version);
                $status = match (true) {
                    !$node => 'unavailable',
                    $matches && $receipt->status === 'failed' => 'failed',
                    $node->last_seen_at < $now - 180 || $node->last_seen_at > $now => 'pending',
                    $enabled && $managed && ($subjects?->get('') !== $serverCores[$serverId]
                        || $subjects?->get($device->id) !== $serverCores[$serverId]) => 'pending',
                    $matches && $receipt->status === 'applied' => 'applied',
                    default => 'pending',
                };
                $statuses[] = [
                    'server_id' => (int) $serverId, 'status' => $status, 'desired_enabled' => $enabled,
                    'operation_id' => $matches ? $receipt->operation_id : null,
                    'applied_at' => $status === 'applied' ? $receipt->applied_at : null,
                    'error_code' => $status === 'failed' ? $receipt->error_code : null,
                ];
            }

            $states = array_column($statuses, 'status');
            $applied = count(array_filter($states, fn ($s) => $s === 'applied'));
            $failed = in_array('failed', $states, true);
            $status = match (true) {
                !$states || !array_diff($states, ['unavailable']) => 'unavailable',
                $allowed && $applied === count($states) && !in_array(true, array_column($statuses, 'desired_enabled'), true) => 'unavailable',
                $applied === count($states) => 'applied',
                $applied > 0 => 'partial',
                $failed => 'failed',
                default => 'pending',
            };
            $sample = $traffic->get($device->id);
            $lastFlow = $flow->get($device->id)?->last_observed_at;
            return array_replace($device->registryData(), [
                'node_sync_status' => $status,
                'node_sync_failed' => $failed,
                'node_sync_confirmed' => $status === 'applied',
                'last_seen_at' => $lastFlow !== null || $sample
                    ? max((int) $lastFlow, (int) $sample?->last_traffic_at) : null,
                'recent_peer_ip' => $device->revoked_at === null && $device->deleted_at === null ? $peers->get($device->id) : null,
                'upload_bytes' => $sample ? (int) $sample->upload_bytes : null,
                'download_bytes' => $sample ? (int) $sample->download_bytes : null,
                'measurement_status' => $sample ? 'partial' : 'unavailable',
                'node_operations' => $includeNodes ? $statuses : null,
            ]);
        }, $devices);
    }
}
