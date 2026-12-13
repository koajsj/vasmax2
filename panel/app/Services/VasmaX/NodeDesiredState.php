<?php

namespace App\Services\VasmaX;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Models\VasmaXNodeCredential;
use App\Services\ServerService;
use Illuminate\Support\Facades\DB;

final class NodeDesiredState
{
    /** Called under the signed node credential lock. Heartbeat and policy ACKs cannot confirm credentials. */
    public static function requireReconciliation(int $serverId): void
    {
        foreach (['v2_vasmax_node_apply_state', 'v2_vasmax_node_account_apply', 'v2_vasmax_node_device_apply'] as $table) {
            DB::table($table)->where('server_id', $serverId)->update(['status' => 'pending', 'applied_at' => null]);
        }
    }

    public function snapshot(int $serverId, bool $managedFlow, int $now, bool $confirm = false, bool $includeNodeConfig = false): array
    {
        $server = Server::query()->lockForUpdate()->findOrFail($serverId);
        // A stopped managed core needs a signed, credential-free bootstrap before it can acknowledge a lease.
        // Once cut over, a compatibility pull must remove credentials even if the global flag is later disabled.
        $credential = VasmaXNodeCredential::whereKey($serverId)->first(['flow_journal_from', 'capabilities']);
        $bound = $managedFlow && FlowPolicy::supportsBoundLease($credential);
        if ($managedFlow) {
            abort_unless(FlowPolicy::requiredCore($server) !== null, 409, 'Unsupported managed core');
            $provision = FlowPolicy::hasCurrentReceipt($server, $now, (bool) config('vasmax.require_flow_core'));
            abort_if($confirm && !$provision, 409, 'A current flow policy receipt is required');
        } else {
            $provision = !config('vasmax.require_flow_core') && $credential?->flow_journal_from === null;
            abort_if($confirm && $credential?->flow_journal_from !== null, 409, 'Cannot confirm a managed node via legacy provisioning');
        }
        $available = $provision
            ? ServerService::getAvailableUsers($server, signedFlow: $managedFlow, signedSnapshot: true)->sortBy('id')->values()
            : collect();
        $accounts = User::query()->with('plan:id,archived_at,allowed_protocols,allowed_node_ids')
            ->whereIntegerInRaw('id', $available->pluck('id')->all())->get()->keyBy('id');
        $blocked = app(TrafficLedger::class)->blockedAccountsForPeriods($accounts, $now);
        $users = [];
        foreach ($available as $row) {
            $account = $accounts->get($row->id);
            if (!$account || (!$bound && FlowPolicy::requiresManagedFlow($account))
                || $account->proxyAccessBlocked() || !AccountPolicy::permits($account, $server)) {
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
        // Do not accept a delayed legacy ACK as confirmation of an identical managed snapshot.
        $contents['flow_control'] = $managedFlow;
        $contents['bound_lease'] = $bound;
        $revision = $server->vasmax_maintenance_operation;
        $versioned = $revision === null ? $contents : $contents + ['maintenance_operation' => $revision];
        $contents['version'] = hash('sha256', json_encode($versioned, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $contents;
    }
}
