<?php

namespace App\Http\Controllers\V2;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Models\VasmaXNodeCredential;
use App\Services\Auth\WebCredentials;
use App\Services\VasmaX\AccountPolicy;
use App\Services\VasmaX\SignedNodeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class VasmaXConnectionController
{
    private const LIVE = 'v2_vasmax_live_connections';
    private const JOBS = 'v2_vasmax_disconnects';
    private const FRESH_SECONDS = 40;
    private const STOCK_MAX_ROWS = 300;
    private const MAX_FLOW_ROWS = 4096;
    // Two cores can each report 2048 complete rows, including DNS names and IPv6 addresses.
    private const MAX_REPORT_BYTES = 4 * 1024 * 1024;
    private const DOMAIN = 'regex:/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/';
    private const UUID = 'regex:/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/';
    private const DEVICE_ID = 'regex:/\A[a-f0-9]{32}\z/';
    private const RECEIPT_STATUSES = ['observed_absent', 'no_match', 'partial', 'failed'];

    public function poll(Request $request, SignedNodeRequest $signed): JsonResponse
    {
        return $signed->executeForJson($request, self::MAX_REPORT_BYTES, function (VasmaXNodeCredential $credential, string $body, int $now): array {
            $server = Server::query()->findOrFail($credential->server_id);
            abort_unless(self::supports($server), 422);
            $payload = json_decode($body, true, 8);
            abort_unless(is_array($payload), 422);
            $report = Validator::make($payload, [
                'available' => ['required', 'boolean'],
                'source' => ['sometimes', Rule::in(['flowcore', 'stock'])],
                'count' => ['required', 'integer', 'min:0', 'max:250000'],
                'connections' => ['present', 'array', 'list', 'max:' . self::MAX_FLOW_ROWS],
                'receipt' => ['sometimes', 'required', 'array:id,status,matched,confirmed,remaining'],
                'receipt.id' => ['required_with:receipt', self::UUID],
                'receipt.status' => ['required_with:receipt', Rule::in(self::RECEIPT_STATUSES)],
                'receipt.matched' => ['required_with:receipt', 'integer', 'min:0', 'max:250000'],
                'receipt.confirmed' => ['required_with:receipt', 'integer', 'min:0', 'max:250000'],
                'receipt.remaining' => ['nullable', 'integer', 'min:0', 'max:250000'],
            ])->validate();

            $source = $report['source'] ?? 'stock';
            $count = (int) $report['count'];
            $expected = $source === 'flowcore' ? $count : min(self::STOCK_MAX_ROWS, $count);
            abort_unless(count($report['connections']) === $expected && ($report['available'] || $count === 0), 422);
            abort_unless($source === 'flowcore' || self::stockSupports($server), 422);
            $this->validateConnections($report['connections'], $source, $now);
            if ($source === 'flowcore') {
                $this->assertFlowOwnership((int) $credential->server_id, $report['connections']);
                $this->recordDevicePeers($report['connections'], $now);
            }
            $connections = array_map(static function (array $flow): array {
                unset($flow['peer_ip']);
                return $flow;
            }, $report['connections']);
            DB::table(self::LIVE)->updateOrInsert(['server_id' => $credential->server_id], [
                'key_id' => $credential->key_id,
                'available' => $report['available'],
                'source' => $source,
                'connection_count' => $report['count'],
                'connections' => json_encode($connections, JSON_THROW_ON_ERROR),
                'reported_at' => $now,
            ]);
            $jobs = DB::table(self::JOBS)->where('server_id', $credential->server_id)->where('key_id', $credential->key_id);

            if (isset($report['receipt'])) {
                $receipt = $report['receipt'];
                $remaining = isset($receipt['remaining']) ? (int) $receipt['remaining'] : null;
                $matched = (int) $receipt['matched'];
                $confirmed = (int) $receipt['confirmed'];
                $valid = match ($receipt['status']) {
                    'no_match' => $matched === 0 && $confirmed === 0 && $remaining === 0,
                    'observed_absent' => $matched > 0 && $confirmed === $matched && $remaining === 0,
                    'partial' => $matched > 0 && $confirmed <= $matched && $remaining !== null
                        && ($confirmed < $matched || $remaining > 0),
                    'failed' => $confirmed === 0 && $remaining === null,
                };
                abort_unless($valid, 422);
                (clone $jobs)->where('id', $receipt['id'])->where('status', 'dispatched')
                    ->where('expires_at', '>=', $now - 30)
                    ->update([
                        'status' => $receipt['status'], 'matched' => $matched, 'confirmed' => $confirmed,
                        'remaining' => $remaining, 'finished_at' => $now,
                    ]);
            }

            if (!$report['available']) {
                return ['command' => null];
            }
            $command = (clone $jobs)->where('status', 'queued')->where('expires_at', '>=', $now + 30)
                ->orderBy('expires_at')->orderBy('id')->first(['id', 'scope', 'user_id', 'device_id', 'connection_id', 'expires_at']);
            if ($command !== null) {
                // SignedNodeRequest locks this credential through commit. Never
                // dispatch the same command again after a lost response.
                (clone $jobs)->where('id', $command->id)->update(['status' => 'dispatched']);
                $command->user_id = (int) $command->user_id;
                $command->ttl_seconds = min(25, (int) $command->expires_at - $now - 10);
                unset($command->expires_at);
            }
            return ['command' => $command];
        });
    }

    public function nodes(): JsonResponse
    {
        return $this->response($this->inventory());
    }

    public function inventory(): array
    {
        $live = $this->currentSnapshots();
        $now = time();
        $observedUsers = [];
        $observedDevices = [];
        $nodes = Server::query()->orderBy('id')->get(['id', 'name', 'type', 'protocol_settings'])->map(function (Server $server) use ($now, $live, &$observedUsers, &$observedDevices): array {
            $current = $live->get($server->id);
            $supported = self::supports($server);
            $ready = $supported && $this->isReady($current, $now);
            if ($ready && $current->source === 'flowcore') {
                foreach ($this->rows($current) as $flow) {
                    $observedUsers[$flow['user_id']] = true;
                    if (isset($flow['device_id'])) {
                        $observedDevices[$flow['device_id']] = true;
                    }
                }
            }
            return [
                'id' => (int) $server->id,
                'name' => $server->name,
                'protocol' => AccountPolicy::protocol($server),
                'status' => !$supported ? 'unsupported' : ($ready ? 'ready' : 'unavailable'),
                'count' => $ready ? (int) $current->connection_count : null,
                'reported_at' => $current === null ? null : (int) $current->reported_at,
                'source' => $current?->source,
            ];
        });
        $covered = $nodes->where('status', 'ready')->where('source', 'flowcore');
        $complete = $nodes->isNotEmpty() && $covered->count() === $nodes->count();
        $devices = VasmaXDevice::query()->toBase()->whereNull('deleted_at')
            ->selectRaw('COUNT(*) AS registered, COUNT(revoked_at) AS disabled')->first();
        $activeDevices = 0;
        foreach (array_chunk(array_keys($observedDevices), 500) as $ids) {
            $activeDevices += VasmaXDevice::query()->whereIn('id', $ids)
                ->whereNull('revoked_at')->whereNull('deleted_at')->count();
        }
        return ['items' => $nodes, 'metrics' => [
            'registered_devices' => (int) $devices->registered,
            'disabled_devices' => (int) $devices->disabled,
            'online_connections' => $complete ? $covered->sum('count') : null,
            'online_users' => $complete ? count($observedUsers) : null,
            'online_devices' => $complete ? $activeDevices : null,
            'observed_connections' => $covered->isEmpty() ? null : $covered->sum('count'),
            'observed_devices' => $covered->isEmpty() ? null : $activeDevices,
            'observed_users' => $covered->isEmpty() ? null : count($observedUsers),
            'covered_nodes' => $covered->count(), 'total_nodes' => $nodes->count(),
        ]];
    }

    public function connections(Request $request, int $id): JsonResponse
    {
        $server = Server::query()->findOrFail($id, ['id', 'type', 'protocol_settings']);
        $snapshot = $this->currentSnapshots([$id])->get($id);
        abort_unless(self::supports($server) && $this->isReady($snapshot, time()), 409, '节点暂无新鲜的连接记录。');
        $selector = $this->selector($request);
        $items = $this->matchingRows($snapshot, $selector);
        return $this->response([
            'items' => $items,
            'count' => $selector === [] ? (int) $snapshot->connection_count : count($items),
            'snapshot_truncated' => $this->snapshotTruncated($snapshot),
            'reported_at' => (int) $snapshot->reported_at,
            'source' => $snapshot->source,
        ]);
    }

    public function ownSummary(Request $request): JsonResponse
    {
        return $this->response($this->summaryFor($request->user()));
    }

    public function summaryFor(User $user): array
    {
        $nodes = Server::query()
            ->where(function ($query) use ($user): void {
                $query->whereIn('id', DB::table('v2_vasmax_node_authorized_users')
                    ->select('server_id')->where('user_id', $user->id));
                if ($user->group_id !== null) {
                    $query->orWhereJsonContains('group_ids', (string) $user->group_id)
                        ->orWhereJsonContains('group_ids', (int) $user->group_id);
                }
            })
            ->get(['id', 'type', 'protocol_settings'])
            ->filter(fn (Server $node) => AccountPolicy::permits($user, $node));
        $snapshots = $this->currentSnapshots($nodes->modelKeys());
        $now = time();
        $devices = [];
        $count = $covered = 0;

        foreach ($nodes as $node) {
            $snapshot = $snapshots->get($node->id);
            if (!self::supports($node) || !$this->isReady($snapshot, $now)
                || $snapshot->source !== 'flowcore') {
                continue;
            }
            $covered++;
            foreach ($this->matchingRows($snapshot, ['user_id' => $user->id]) as $flow) {
                $count++;
                if (isset($flow['device_id'])) {
                    $devices[$flow['device_id']] = true;
                }
            }
        }

        $onlineDevices = 0;
        foreach (array_chunk(array_keys($devices), 500) as $ids) {
            $onlineDevices += VasmaXDevice::query()->where('user_id', $user->id)->whereIn('id', $ids)
                ->whereNull('revoked_at')->whereNull('deleted_at')->count();
        }

        return [
            'observed_devices' => $covered ? $onlineDevices : null,
            'observed_connections' => $covered ? $count : null,
            'covered_nodes' => $covered,
            'total_nodes' => $nodes->count(),
        ];
    }

    public function lookup(Request $request): JsonResponse
    {
        $selector = $this->selector($request);
        abort_if($selector === [], 422, '请选择账号或设备。');
        $snapshots = $this->currentSnapshots();
        $now = time();
        $items = [];
        $count = 0;
        $covered = 0;
        $snapshotTruncated = false;
        $nodes = Server::query()->orderBy('id')->get(['id', 'name', 'type', 'protocol_settings']);
        foreach ($nodes as $node) {
            $snapshot = $snapshots->get($node->id);
            if (!self::supports($node) || !$this->isReady($snapshot, $now)) {
                continue;
            }
            if ($snapshot->source === 'flowcore') {
                $covered++;
            }
            $snapshotTruncated = $snapshotTruncated || $this->snapshotTruncated($snapshot);
            foreach ($this->matchingRows($snapshot, $selector) as $row) {
                $count++;
                if (count($items) < 500) {
                    $items[] = $row + ['node_id' => (int) $node->id, 'node_name' => $node->name, 'reported_at' => (int) $snapshot->reported_at];
                }
            }
        }
        return $this->response(['items' => $items, 'count' => $count, 'truncated' => $count > count($items),
            'snapshot_truncated' => $snapshotTruncated,
            'covered_nodes' => $covered, 'total_nodes' => $nodes->count()]);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $input = $request->validate([
            'scope' => ['required', Rule::in(['connection', 'account', 'device'])],
            'server_id' => ['required_if:scope,connection', 'prohibited_unless:scope,connection', 'integer', 'min:1'],
            'connection_id' => ['required_if:scope,connection', 'prohibited_unless:scope,connection', self::UUID],
            'user_id' => ['required_if:scope,account', 'prohibited_unless:scope,account', 'integer', 'min:1', 'max:9999999999'],
            'device_id' => ['required_if:scope,device', 'prohibited_unless:scope,device', self::DEVICE_ID],
        ]);
        $scope = $input['scope'];
        $deviceId = $input['device_id'] ?? null;
        $userId = match ($scope) {
            'device' => (int) VasmaXDevice::query()->findOrFail($deviceId)->user_id,
            'account' => (int) User::query()->findOrFail($input['user_id'])->id,
            'connection' => null,
        };
        $actor = $request->user();
        $requestId = (string) Str::uuid();
        $serverId = $input['server_id'] ?? null;
        $connectionId = $input['connection_id'] ?? null;

        [$data, $userId, $deviceId] = DB::transaction(function () use ($actor, $requestId, $scope, $userId, $deviceId, $serverId, $connectionId): array {
            // Take the same lock as signed polls before opening a repeatable-read snapshot.
            $credentials = VasmaXNodeCredential::query()->when($serverId !== null, fn ($query) => $query->whereKey($serverId))
                ->whereNull('revoked_at')->orderBy('server_id')->lockForUpdate()->pluck('key_id', 'server_id');
            // Signed policy issuance locks node credentials before user rows too.
            $admin = WebCredentials::lockSessionUser($actor);
            $servers = Server::query()->when($serverId !== null, fn ($query) => $query->whereKey($serverId))
                ->orderBy('id')->get(['id', 'type', 'protocol_settings']);
            if ($serverId !== null) {
                abort_if($servers->isEmpty(), 404);
            }
            $supported = $servers->filter(self::supports(...));
            $fields = ['server_id', 'key_id', 'available', 'reported_at'];
            if ($scope === 'connection') {
                $fields[] = 'connections';
            }
            $snapshots = DB::table(self::LIVE)->whereIn('server_id', $credentials->keys())->get($fields)->keyBy('server_id');
            $now = time();
            $busy = DB::table(self::JOBS)->whereIn('server_id', $credentials->keys())
                ->whereIn('status', ['queued', 'dispatched'])->where('expires_at', '>', $now)
                ->pluck('key_id', 'key_id');
            $unavailable = [];
            $count = 0;
            foreach ($supported as $server) {
                $id = (int) $server->id;
                $key = $credentials->get($id);
                $snapshot = $snapshots->get($id);
                if ($key === null || !$this->isReady($snapshot, $now) || $snapshot->key_id !== $key) {
                    $unavailable[] = ['server_id' => $id, 'status' => 'unavailable'];
                    continue;
                }
                if ($busy->has($key)) {
                    $unavailable[] = ['server_id' => $id, 'status' => 'busy'];
                    continue;
                }
                if ($scope === 'connection') {
                    $item = collect($this->rows($snapshot))
                        ->firstWhere('connection_id', $connectionId);
                    abort_if($item === null, 409, '连接已不在最新清单中，请刷新。');
                    $userId = (int) $item['user_id'];
                    $deviceId = $item['device_id'] ?? null;
                }
                DB::table(self::JOBS)->insert([
                    'id' => (string) Str::uuid(), 'request_id' => $requestId, 'admin_id' => $admin->id,
                    'server_id' => $id, 'key_id' => $key, 'scope' => $scope, 'user_id' => $userId,
                    'device_id' => $deviceId, 'connection_id' => $connectionId, 'status' => 'queued',
                    'expires_at' => $now + 90,
                ]);
                $count++;
            }
            return [[
                'id' => $count > 0 ? $requestId : null, 'queued' => $count, 'unavailable' => $unavailable,
                'unsupported' => $servers->count() - $supported->count(),
            ], $userId, $deviceId];
        }, 3);

        $request->attributes->set('vasmax_disconnect_audit', [
            'scope' => $scope, 'server_id' => $serverId, 'user_id' => $userId,
            'device_id' => $deviceId, 'connection_id' => $connectionId,
            'request_id' => $data['id'], 'queued' => $data['queued'],
        ]);
        return $this->response($data, $data['queued'] > 0 ? 202 : 200);
    }

    public function status(Request $request, string $requestId): JsonResponse
    {
        $now = time();
        $items = DB::table(self::JOBS . ' as jobs')
            ->leftJoin('v2_vasmax_node_credentials as credentials', 'credentials.server_id', '=', 'jobs.server_id')
            ->where('jobs.request_id', $requestId)->where('jobs.admin_id', $request->user()->id)->orderBy('jobs.server_id')
            ->get(['jobs.server_id', 'jobs.status', 'jobs.matched', 'jobs.confirmed', 'jobs.remaining',
                'jobs.expires_at', 'jobs.finished_at', 'jobs.key_id', 'credentials.key_id as current_key', 'credentials.revoked_at'])
            ->map(function (object $row) use ($now): array {
                $status = $row->status;
                if ($row->expires_at <= $now || $row->current_key !== $row->key_id || $row->revoked_at !== null) {
                    $status = match ($status) {
                        'dispatched' => 'unknown',
                        'queued' => 'not_sent',
                        default => $status,
                    };
                }
                return [
                    'server_id' => (int) $row->server_id, 'status' => $status,
                    'matched' => $row->matched, 'confirmed' => $row->confirmed, 'remaining' => $row->remaining,
                    'finished_at' => $row->finished_at,
                ];
            });
        abort_if($items->isEmpty(), 404);
        return $this->response(['items' => $items]);
    }

    private static function supports(Server $server): bool
    {
        return self::stockSupports($server) || in_array(AccountPolicy::protocol($server), ['vless', 'vmess', 'trojan', 'naive'], true);
    }

    private static function stockSupports(Server $server): bool
    {
        return in_array(AccountPolicy::protocol($server), ['hysteria2', 'tuic', 'anytls', 'socks'], true);
    }

    private function currentSnapshots(?array $serverIds = null): Collection
    {
        return DB::table(self::LIVE . ' as live')
            ->join('v2_vasmax_node_credentials as credentials', function ($join): void {
                $join->on('credentials.server_id', '=', 'live.server_id')->on('credentials.key_id', '=', 'live.key_id');
            })->whereNull('credentials.revoked_at')
            ->when($serverIds !== null, fn ($query) => $query->whereIn('live.server_id', $serverIds))
            ->get(['live.*'])->keyBy('server_id');
    }

    private function snapshotTruncated(object $snapshot): bool
    {
        return $snapshot->source === 'stock' && $snapshot->connection_count > self::STOCK_MAX_ROWS;
    }

    private function rows(object $snapshot): array
    {
        return json_decode($snapshot->connections, true, 8, JSON_THROW_ON_ERROR);
    }

    private function validateConnections(array $connections, string $source, int $now): void
    {
        // Bound wildcard expansion, but enforce uniqueness across the entire signed snapshot.
        $seen = [];
        foreach (array_chunk($connections, 64, true) as $batch) {
            Validator::make(['connections' => $batch], [
                'connections.*' => ['required', 'array:connection_id,user_id,device_id,network,core_type,destination,destination_ip,peer_ip,start_time,last_seen,connection_status,upload_bytes,download_bytes'],
                'connections.*.connection_id' => ['required', self::UUID],
                'connections.*.user_id' => ['required', 'integer', 'min:1', 'max:9999999999'],
                'connections.*.device_id' => ['sometimes', 'string', self::DEVICE_ID],
                'connections.*.network' => ['required', Rule::in(['tcp', 'udp'])],
                'connections.*.core_type' => ['sometimes', Rule::in(['xray', 'sing-box'])],
                'connections.*.destination' => ['sometimes', 'string', 'max:253', self::DOMAIN],
                'connections.*.destination_ip' => ['sometimes', 'ip'],
                'connections.*.peer_ip' => ['sometimes', 'ip'],
                'connections.*.start_time' => ['sometimes', 'integer', 'min:1'],
                'connections.*.last_seen' => ['sometimes', 'integer', 'min:1'],
                'connections.*.connection_status' => ['sometimes', Rule::in(['active', 'closing'])],
                'connections.*.upload_bytes' => ['sometimes', 'integer', 'min:0', 'max:9007199254740991'],
                'connections.*.download_bytes' => ['sometimes', 'integer', 'min:0', 'max:9007199254740991'],
            ])->stopOnFirstFailure()->validate();
            foreach ($batch as $flow) {
                $id = $flow['connection_id'];
                abort_if(isset($seen[$id]), 422, 'Duplicate connection ID.');
                $seen[$id] = true;
                if ($source === 'flowcore') {
                    abort_unless(isset($flow['core_type'], $flow['start_time'], $flow['last_seen'], $flow['connection_status'],
                        $flow['upload_bytes'], $flow['download_bytes'])
                        && $flow['start_time'] <= $flow['last_seen'] && $flow['last_seen'] <= $now + 300, 422);
                }
            }
        }
    }

    private function recordDevicePeers(array $flows, int $now): void
    {
        $peers = [];
        foreach ($flows as $flow) {
            if (!isset($flow['device_id'], $flow['peer_ip']) || $flow['last_seen'] <= $now - 86400) {
                continue;
            }
            $id = $flow['device_id'];
            $observed = min($now, (int) $flow['last_seen']);
            if (isset($peers[$id]) && $peers[$id]['observed_at'] >= $observed) {
                continue;
            }
            $peers[$id] = ['device_id' => $id, 'user_id' => (int) $flow['user_id'],
                'peer_ip' => $flow['peer_ip'], 'observed_at' => $observed];
        }
        ksort($peers);
        foreach (array_chunk($peers, 500, true) as $batch) {
            $current = DB::table('v2_vasmax_device_peer')->whereIn('device_id', array_keys($batch))
                ->get(['device_id', 'peer_ip', 'observed_at'])->keyBy('device_id');
            $new = array_diff_key($batch, $current->all());
            if ($new !== []) {
                DB::table('v2_vasmax_device_peer')->insertOrIgnore(array_values($new));
            }
            foreach ($batch as $id => $row) {
                $previous = $current->get($id);
                if ($previous && ($previous->observed_at >= $row['observed_at']
                    || ($previous->peer_ip === $row['peer_ip'] && $previous->observed_at >= $row['observed_at'] - 60))) {
                    continue;
                }
                DB::table('v2_vasmax_device_peer')->where('device_id', $id)
                    ->where('observed_at', '<', $row['observed_at'])
                    ->update(['peer_ip' => $row['peer_ip'], 'observed_at' => $row['observed_at']]);
            }
        }
    }

    private function assertFlowOwnership(int $serverId, array $flows): void
    {
        $userIds = array_values(array_unique(array_column($flows, 'user_id')));
        foreach (array_chunk($userIds, 500) as $ids) {
            $count = DB::table('v2_vasmax_node_authorized_users')->where('server_id', $serverId)->whereIn('user_id', $ids)->count();
            abort_unless($count === count($ids), 422, 'Connection report contains an unauthorized account.');
        }
        $owners = [];
        foreach (array_chunk(array_values(array_unique(array_column($flows, 'device_id'))), 500) as $ids) {
            $owners += VasmaXDevice::query()->whereIn('id', $ids)->pluck('user_id', 'id')->all();
        }
        foreach ($flows as $flow) {
            if (isset($flow['device_id'])) {
                abort_unless((int) ($owners[$flow['device_id']] ?? 0) === (int) $flow['user_id'], 422,
                    'Connection report contains an invalid device identity.');
            }
        }
    }

    private function selector(Request $request): array
    {
        return $request->validate([
            'user_id' => ['sometimes', 'integer', 'min:1', 'max:9999999999'],
            'device_id' => ['sometimes', 'string', self::DEVICE_ID],
        ]);
    }

    private function matchingRows(object $snapshot, array $selector): array
    {
        return array_values(array_filter($this->rows($snapshot), static function (array $row) use ($selector): bool {
            return (!isset($selector['user_id']) || (int) $selector['user_id'] === (int) $row['user_id'])
                && (!isset($selector['device_id']) || $selector['device_id'] === ($row['device_id'] ?? null));
        }));
    }

    private function isReady(?object $snapshot, int $now): bool
    {
        return $snapshot !== null && $snapshot->available
            && $snapshot->reported_at >= $now - self::FRESH_SECONDS && $snapshot->reported_at <= $now;
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => $data], $status, ['Cache-Control' => 'no-store']);
    }
}
