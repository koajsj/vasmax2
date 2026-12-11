<?php

namespace App\Services\VasmaX;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Services\ServerService;

final class NodeDesiredState
{
    public function snapshot(int $serverId, bool $managedFlow, int $now, bool $confirm = false, bool $includeNodeConfig = false): array
    {
        $server = Server::query()->lockForUpdate()->findOrFail($serverId);
        if (config('vasmax.require_flow_core')) {
            abort_unless($managedFlow && FlowPolicy::requiredCore($server) !== null, 409, 'A managed flow core is required');
        }
        if ($managedFlow && $confirm) {
            abort_unless(FlowPolicy::hasCurrentReceipt($server, $now), 409, 'A current flow policy receipt is required');
        }
        $available = ServerService::getAvailableUsers($server, signedFlow: $managedFlow)->sortBy('id')->values();
        $accounts = User::query()->with('plan:id,archived_at,allowed_protocols,allowed_node_ids')
            ->whereIntegerInRaw('id', $available->pluck('id')->all())->get()->keyBy('id');
        $blocked = app(TrafficLedger::class)->blockedAccountsForPeriods($accounts, $now);
        $users = [];
        foreach ($available as $row) {
            $account = $accounts->get($row->id);
            if (!$account || $account->proxyAccessBlocked() || !AccountPolicy::permits($account, $server)) {
                continue;
            }
            if (isset($blocked[$row->id])) {
                continue;
            }
            $users[] = ['id' => (int) $row->id, 'uuid' => $account->uuid,
                'speed_limit' => $row->speed_limit, 'device_limit' => $row->device_limit];
        }
        $allowed = AccountPolicy::supportsDevice(AccountPolicy::protocol($server)) ? array_column($users, 'id') : [];
        $devices = [];
        foreach (VasmaXDevice::query()->whereIntegerInRaw('user_id', $allowed)->whereNull('deleted_at')
            ->whereNull('revoked_at')->whereNotNull('credential_uuid')->orderBy('id')
            ->get(['id', 'user_id', 'credential_uuid', 'credential_version']) as $device) {
            $devices[] = ['device_id' => $device->id, 'user_id' => $device->user_id,
                'uuid' => $device->credential_uuid, 'credential_version' => (int) $device->credential_version];
        }
        $contents = ['users' => $users, 'devices' => $devices];
        if ($includeNodeConfig) {
            $config = ServerService::buildPollingNodeConfig($server);
            $contents['server_id'] = (int) $server->id;
            $contents['node_config'] = array_intersect_key($config, array_flip([
                'server_port', 'server_name', 'padding_scheme', 'routes', 'base_config',
            ]));
        }
        $revision = $server->vasmax_maintenance_operation;
        $versioned = $revision === null ? $contents : $contents + ['maintenance_operation' => $revision];
        $contents['version'] = hash('sha256', json_encode($versioned, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $contents;
    }
}
