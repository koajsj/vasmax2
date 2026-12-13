<?php

namespace App\Http\Controllers\V2\Server;

use App\Models\VasmaXNodeCredential;
use App\Services\VasmaX\NodeDesiredState;
use App\Services\VasmaX\SignedNodeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class VasmaXDesiredStateController
{
    public function __construct(private readonly SignedNodeRequest $signed, private readonly NodeDesiredState $desired) {}

    public function fetch(Request $request): JsonResponse
    {
        return $this->signed->executeForJson($request, 1024, function (VasmaXNodeCredential $node, string $body, int $now): array {
            $options = json_decode($body);
            abort_unless($options instanceof \stdClass, 422, 'Invalid desired state request');
            foreach ((array) $options as $key => $value) {
                abort_unless(in_array($key, ['flow_control', 'node_config'], true) && $value === true, 422, 'Invalid desired state request');
            }
            $managedFlow = $options->flow_control ?? false;
            $state = $this->desired->snapshot((int) $node->server_id, $managedFlow, $now, includeNodeConfig: $options->node_config ?? false);
            $new = array_column($state['users'], 'uuid', 'id');
            $known = DB::table('v2_vasmax_node_account_apply')->where('server_id', $node->server_id)->get()->keyBy('user_id');
            $accountOperations = [];
            $authorizedUsers = [];
            foreach (array_unique(array_merge(array_keys($new), $known->keys()->all())) as $userId) {
                $enabled = isset($new[$userId]);
                $credentialHash = $enabled ? hash('sha256', $new[$userId]) : null;
                $key = ['server_id' => $node->server_id, 'user_id' => $userId];
                $previous = $known->get($userId);
                if ($enabled) {
                    $authorizedUsers[] = $key + [
                        'first_offered_at' => $now, 'last_offered_at' => $now,
                    ];
                }
                $changed = !$previous || (bool) $previous->desired_enabled !== $enabled
                    || $previous->credential_hash !== $credentialHash;
                if (!$changed && ($previous->status === 'applied' || $previous->desired_version === $state['version'])) {
                    continue;
                }
                $accountOperations[] = $key + [
                    'operation_id' => $changed ? bin2hex(random_bytes(32)) : $previous->operation_id,
                    'desired_version' => $state['version'], 'desired_enabled' => $enabled, 'credential_hash' => $credentialHash,
                    'status' => 'pending', 'applied_at' => null,
                ];
            }
            foreach (array_chunk($authorizedUsers, 500) as $rows) {
                DB::table('v2_vasmax_node_authorized_users')->upsert($rows, ['server_id', 'user_id'], ['last_offered_at']);
            }
            foreach (array_chunk($accountOperations, 500) as $rows) {
                DB::table('v2_vasmax_node_account_apply')->upsert($rows, ['server_id', 'user_id'], [
                    'operation_id', 'desired_version', 'desired_enabled', 'credential_hash', 'status', 'applied_at',
                ]);
            }
            $activeDevices = array_column($state['devices'], 'credential_version', 'device_id');
            $knownDevices = DB::table('v2_vasmax_node_device_apply')
                ->where('server_id', $node->server_id)->get()->keyBy('device_id');
            $deviceOperations = [];
            foreach (array_unique(array_merge(array_keys($activeDevices), $knownDevices->keys()->all())) as $deviceId) {
                $enabled = isset($activeDevices[$deviceId]);
                $credentialVersion = $activeDevices[$deviceId] ?? null;
                $key = ['server_id' => $node->server_id, 'device_id' => $deviceId];
                $previous = $knownDevices->get($deviceId);
                $changed = !$previous || (bool) $previous->desired_enabled !== $enabled
                    || ($enabled && (int) $previous->credential_version !== $credentialVersion);
                if (!$changed && $previous->status === 'applied') {
                    continue;
                }
                if (!$changed && $previous->desired_version === $state['version']) {
                    continue;
                }
                $deviceOperations[] = $key + [
                    'operation_id' => $changed ? bin2hex(random_bytes(32)) : $previous->operation_id,
                    'desired_version' => $state['version'], 'desired_enabled' => $enabled,
                    'credential_version' => $credentialVersion, 'status' => 'pending',
                    'offered_at' => $now, 'applied_at' => null, 'error_code' => null,
                ];
            }
            foreach (array_chunk($deviceOperations, 500) as $rows) {
                DB::table('v2_vasmax_node_device_apply')->upsert($rows, ['server_id', 'device_id'], [
                    'operation_id', 'desired_version', 'desired_enabled', 'credential_version', 'status', 'offered_at', 'applied_at', 'error_code',
                ]);
            }
            // A → B → A may have the same hash as the last ACK but new pending operations.
            $offer = ['offered_version' => $state['version'], 'offered_at' => $now, 'offered_managed_flow' => $managedFlow];
            if ($accountOperations || $deviceOperations) {
                $offer['status'] = 'pending';
                $offer['error_code'] = null;
            }
            DB::table('v2_vasmax_node_apply_state')->updateOrInsert(['server_id' => $node->server_id], $offer);
            return $state;
        });
    }

    public function acknowledge(Request $request): JsonResponse
    {
        return $this->signed->executeForJson($request, 2048, function (VasmaXNodeCredential $node, string $body, int $now): array {
            $payload = json_decode($body, true);
            abort_unless(is_array($payload) && array_diff(array_keys($payload), ['version', 'status', 'node_config']) === []
                && (!array_key_exists('node_config', $payload) || $payload['node_config'] === true) && isset($payload['version'], $payload['status'])
                && is_string($payload['version']) && preg_match('/\A[0-9a-f]{64}\z/', $payload['version'])
                && in_array($payload['status'], ['applied', 'failed'], true), 422, 'Invalid apply acknowledgement');
            $state = DB::table('v2_vasmax_node_apply_state')->where('server_id', $node->server_id)->lockForUpdate()->first();
            abort_unless($state && hash_equals((string) $state->offered_version, $payload['version']), 409, 'Snapshot was superseded');
            $managedFlow = (bool) ($state->offered_managed_flow ?? config('vasmax.require_flow_core'));
            $current = $this->desired->snapshot((int) $node->server_id, managedFlow: $managedFlow, now: $now,
                confirm: $payload['status'] === 'applied', includeNodeConfig: $payload['node_config'] ?? false);
            abort_unless(hash_equals($current['version'], $payload['version']), 409, 'Desired state changed');
            if ($state->status === 'applied' && hash_equals((string) $state->applied_version, $payload['version'])) {
                abort_unless($payload['status'] === 'applied', 409, 'Snapshot was already confirmed');
                return ['version' => $payload['version'], 'status' => 'applied', 'server_id' => (int) $node->server_id];
            }
            $update = ['status' => $payload['status'], 'error_code' => $payload['status'] === 'failed' ? 'CORE_APPLY_FAILED' : null];
            if ($payload['status'] === 'applied') {
                $update['applied_version'] = $payload['version'];
                $update['applied_at'] = $now;
            }
            if ($managedFlow && $current['bound_lease']) {
                DB::table('v2_server')->where('id', $node->server_id)
                    ->whereNotNull('vasmax_maintenance_operation')->whereNull('vasmax_maintenance_applied_at')
                    ->update(['vasmax_maintenance_applied_at' => $update['applied_at'] ?? null,
                        'vasmax_maintenance_error' => $update['error_code']]);
            }
            DB::table('v2_vasmax_node_apply_state')->where('server_id', $node->server_id)->update($update);
            DB::table('v2_vasmax_node_account_apply')->where('server_id', $node->server_id)
                ->where('desired_version', $payload['version'])->update([
                    'status' => $payload['status'], 'applied_at' => $payload['status'] === 'applied' ? $now : null,
                ]);
            DB::table('v2_vasmax_node_device_apply')->where('server_id', $node->server_id)
                ->where('desired_version', $payload['version'])->update([
                    'status' => $payload['status'],
                    'applied_at' => $payload['status'] === 'applied' ? $now : null,
                    'error_code' => $payload['status'] === 'failed' ? 'CORE_APPLY_FAILED' : null,
                ]);
            return ['version' => $payload['version'], 'status' => $payload['status'], 'server_id' => (int) $node->server_id];
        });
    }
}
