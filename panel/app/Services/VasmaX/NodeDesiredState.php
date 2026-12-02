<?php

namespace App\Services\VasmaX;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Services\ServerService;

final class NodeDesiredState
{
    public function snapshot(int $serverId, bool $managedFlow, bool $confirm = false): array
    {
        $server = Server::query()->lockForUpdate()->findOrFail($serverId);
        if (config('vasmax.require_flow_core')) {
            abort_unless($managedFlow && FlowPolicy::requiredCore($server) !== null, 409, 'A managed flow core is required');
            abort_if($confirm && !FlowPolicy::hasCurrentReceipt($server, time()), 409, 'A current flow policy receipt is required');
        }
        $available = ServerService::getAvailableUsers($server, signedFlow: $managedFlow)->sortBy('id')->values();
        $accounts = User::query()->with('plan:id,archived_at,allowed_protocols,allowed_node_ids')->whereIn('id', $available->pluck('id'))->get()->keyBy('id');
        $users = [];
        foreach ($available as $row) {
            $account = $accounts->get($row->id);
            if (!$account || $account->proxyAccessBlocked() || !AccountPolicy::permits($account, $server)) {
                continue;
            }
            if (($account->daily_quota_bytes !== null || $account->monthly_quota_bytes !== null)
                && !app(TrafficLedger::class)->allows($account)) {
                continue;
            }
            $users[] = ['id' => (int) $row->id, 'uuid' => $row->uuid,
                'speed_limit' => $row->speed_limit, 'device_limit' => $row->device_limit];
        }
        $allowed = AccountPolicy::supportsDevice(AccountPolicy::protocol($server)) ? array_column($users, 'id') : [];
        $devices = [];
        foreach (VasmaXDevice::query()->whereIn('user_id', $allowed)->whereNull('deleted_at')
            ->whereNull('revoked_at')->orderBy('id')->get() as $device) {
            if ($device->credential_uuid !== null) {
                $devices[] = ['device_id' => $device->id, 'user_id' => $device->user_id,
                    'uuid' => $device->credential_uuid, 'credential_version' => (int) $device->credential_version];
            }
        }
        $contents = ['users' => $users, 'devices' => $devices];
        $revision = $server->vasmax_maintenance_operation;
        $versioned = $revision === null ? $contents : $contents + ['maintenance_operation' => $revision];
        $contents['version'] = hash('sha256', json_encode($versioned, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $contents;
    }
}
