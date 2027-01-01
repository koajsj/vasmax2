<?php

namespace App\Services;

use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerRoute;
use App\Models\User;
use App\Models\VasmaXNodeCredential;
use App\Services\Plugin\HookManager;
use App\Services\VasmaX\AccountPolicy;
use App\Services\VasmaX\FlowPolicy;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ServerService
{
    // JSON references have no foreign keys. Hold their rows through the node write.
    public static function lockNodeReferences(array $data): void
    {
        foreach (['group_ids' => ServerGroup::class, 'route_ids' => ServerRoute::class] as $key => $model) {
            $ids = $data[$key] ?? [];
            if ($ids === []) {
                continue;
            }
            $rows = $model::whereIntegerInRaw('id', $ids)->orderBy('id')->sharedLock()->get(['id']);
            abort_unless($rows->count() === count($ids), 409, '权限组或路由已变化，请刷新后再保存。');
        }
    }

    public static function usesFlowAccounting(?VasmaXNodeCredential $credential): bool
    {
        return (bool) config('vasmax.require_flow_core') || $credential?->flow_journal_from !== null;
    }

    /**
     * 获取所有服务器列表
     * @return Collection
     */
    public static function getAllServers(): Collection
    {
        $query = Server::orderBy('sort', 'ASC');

        return $query->get()->append([
            'last_check_at',
            'last_push_at',
            'online',
            'is_online',
            'available_status',
            'cache_key',
            'load_status',
            'metrics',
            'online_conn'
        ]);
    }

    /**
     * 获取指定用户可用的服务器列表
     * @param User $user
     * @return array
     */
    public static function getAvailableServers(User $user): array
    {
        if ($user->group_id === null) {
            return [];
        }

        $servers = Server::inGroup((int) $user->group_id)
            ->where('show', true)->whereNull('vasmax_drained_at')
            ->orderBy('sort', 'ASC')->with('parent:id,created_at')
            ->get()->filter(fn (Server $node) => AccountPolicy::permits($user, $node));
        if ($servers->isEmpty()) {
            return [];
        }

        $strict = FlowPolicy::requiresManagedFlow($user);
        $managed = $strict ? collect() : VasmaXNodeCredential::whereNotNull('flow_journal_from')
            ->whereIntegerInRaw('server_id', $servers->modelKeys())->pluck('server_id', 'server_id');
        $flowNodes = $strict || $managed->isNotEmpty() ? FlowPolicy::subscriptionCores($user, time()) : collect();
        $servers = $servers
            ->filter(fn (Server $node) => (!$strict && !$managed->has($node->id))
                || ($flowNodes->has($node->id) && $flowNodes->get($node->id) === FlowPolicy::requiredCore($node)))
            ->values()
            ->append(['last_check_at', 'last_push_at', 'online', 'is_online', 'available_status', 'cache_key', 'server_key']);

        $servers = collect($servers)->map(function ($server) use ($user) {
            // 判断动态端口
            if (str_contains($server->port, '-')) {
                $port = $server->port;
                $server->port = (int) Helper::randomPort($port);
                $server->ports = $port;
            } else {
                $server->port = (int) $server->port;
            }
            $server->password = $server->generateServerPassword($user);
            $server->rate = $server->getCurrentRate();
            $server->unsetRelation('parent');
            return $server;
        })->toArray();

        return $servers;
    }

    public static function allowsLegacyPull(Server $node): bool
    {
        // Revoked and rotated signing keys never re-enable token-only provisioning.
        return !config('vasmax.require_flow_core') && $node->vasmax_drained_at === null
            && !VasmaXNodeCredential::whereKey($node->id)->exists();
    }

    public static function getAvailableUsers(Server $node, bool $signedFlow = false, bool $signedSnapshot = false)
    {
        if ($node->vasmax_drained_at !== null || (!$signedFlow && !$signedSnapshot && !self::allowsLegacyPull($node))) {
            return collect();
        }
        $users = User::query()
            ->whereIn('group_id', $node->group_ids ?? [])
            ->when(!$signedFlow, fn ($query) => $query->whereNull('daily_quota_bytes')->whereNull('monthly_quota_bytes'))
            ->whereRaw('u + d < transfer_enable')
            ->proxyEligible()
            ->with('plan:id,archived_at,allowed_protocols,allowed_node_ids,speed_limit,upload_mbps,download_mbps')
            ->select([
                'id',
                'plan_id',
                'uuid',
                'speed_limit',
                'device_limit',
                'allowed_protocols',
                'allowed_node_ids',
            ])
            ->get()
            ->filter(fn (User $user) => AccountPolicy::permits($user, $node))
            ->map(function (User $user): object {
                $data = $user->only(['id', 'uuid', 'speed_limit', 'device_limit']);
                $data['speed_limit'] = AccountPolicy::rateLimits($user)['total_mbps'] ?: null;
                return (object) $data;
            })
            ->values();
        // Snapshot eligible IDs before calling hooks that can mutate the collection.
        $eligible = array_fill_keys($users->pluck('id')->all(), true);
        $offered = HookManager::filter('server.users.get', $users, $node);
        return $offered->filter(fn ($user) => isset($eligible[data_get($user, 'id')]))->values();
    }

    // 获取路由规则
    public static function getRoutes(array $routeIds)
    {
        $routes = ServerRoute::select(['id', 'match', 'action', 'action_value'])->whereIn('id', $routeIds)->orderBy('id')->get();
        return $routes->each(function (ServerRoute $route): void {
            if (is_array($route->match)) {
                // Older edits filtered blanks without reindexing; the node expects a JSON list.
                $route->match = array_values($route->match);
            }
        });
    }

    /** Optional legacy heartbeat writes must not undo a successful traffic response. */
    public static function noteLegacyTraffic(Server $node, string $protocol, int $accepted): void
    {
        $key = 'SERVER_' . strtoupper($protocol);
        try {
            if (Cache::putMany([
                CacheKey::get($key . '_ONLINE_USER', $node->id) => $accepted,
                CacheKey::get($key . '_LAST_PUSH_AT', $node->id) => time(),
            ], 3600)) {
                return;
            }
        } catch (\Exception) {
            // A legacy resend has no idempotency key; report telemetry separately.
        }
        Log::warning('Legacy node traffic telemetry cache write failed', ['server_id' => $node->id]);
    }

    /**
     * Update node metrics and load status
     */
    public static function updateMetrics(Server $node, array $metrics): bool
    {
        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;
        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);

        $metricsData = [
            'uptime' => (int) ($metrics['uptime'] ?? 0),
            'goroutines' => (int) ($metrics['goroutines'] ?? 0),
            'active_connections' => (int) ($metrics['active_connections'] ?? 0),
            'total_connections' => (int) ($metrics['total_connections'] ?? 0),
            'total_users' => (int) ($metrics['total_users'] ?? 0),
            'active_users' => (int) ($metrics['active_users'] ?? 0),
            'inbound_speed' => (int) ($metrics['inbound_speed'] ?? 0),
            'outbound_speed' => (int) ($metrics['outbound_speed'] ?? 0),
            'cpu_per_core' => $metrics['cpu_per_core'] ?? [],
            'load' => $metrics['load'] ?? [],
            'speed_limiter' => $metrics['speed_limiter'] ?? [],
            'gc' => $metrics['gc'] ?? [],
            'api' => $metrics['api'] ?? [],
            'ws' => $metrics['ws'] ?? [],
            'limits' => $metrics['limits'] ?? [],
            'updated_at' => now()->timestamp,
            'kernel_status' => (bool) ($metrics['kernel_status'] ?? false),
        ];

        return Cache::put(
            CacheKey::get('SERVER_' . $nodeType . '_METRICS', $nodeId),
            $metricsData,
            $cacheTime
        );
    }

    public static function buildPollingNodeConfig(Server $node): array
    {
        return self::buildNodeConfig($node) + ['base_config' => [
            'push_interval' => (int) admin_setting('server_push_interval', 60),
            'pull_interval' => (int) admin_setting('server_pull_interval', 60),
        ]];
    }

    public static function buildNodeConfig(Server $node): array
    {
        $nodeType = $node->type;
        $protocolSettings = $node->protocol_settings;
        $serverPort = $node->server_port;
        $host = $node->host;

        $baseConfig = [
            'protocol' => $nodeType,
            'listen_ip' => '0.0.0.0',
            'server_port' => (int) $serverPort,
            'network' => data_get($protocolSettings, 'network'),
            'networkSettings' => data_get($protocolSettings, 'network_settings') ?: null,
        ];

        $response = match ($nodeType) {
            'shadowsocks' => [
                ...$baseConfig,
                'cipher' => $protocolSettings['cipher'],
                'plugin' => $protocolSettings['plugin'],
                'plugin_opts' => $protocolSettings['plugin_opts'],
                'server_key' => match ($protocolSettings['cipher']) {
                        '2022-blake3-aes-128-gcm' => Helper::getServerKey($node->created_at, 16),
                        '2022-blake3-aes-256-gcm' => Helper::getServerKey($node->created_at, 32),
                        '2022-blake3-chacha20-poly1305' => Helper::getServerKey($node->created_at, 32),
                        default => null,
                    },
            ],
            'vmess' => [
                ...$baseConfig,
                'tls' => (int) $protocolSettings['tls'],
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            'trojan' => [
                ...$baseConfig,
                'host' => $host,
                'server_name' => $protocolSettings['server_name'],
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            'vless' => [
                ...$baseConfig,
                'tls' => (int) $protocolSettings['tls'],
                'flow' => $protocolSettings['flow'],
                'tls_settings' => match ((int) $protocolSettings['tls']) {
                        2 => $protocolSettings['reality_settings'],
                        default => $protocolSettings['tls_settings'],
                    },
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            'hysteria' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'version' => (int) $protocolSettings['version'],
                'host' => $host,
                'server_name' => $protocolSettings['tls']['server_name'],
                'up_mbps' => (int) $protocolSettings['bandwidth']['up'],
                'down_mbps' => (int) $protocolSettings['bandwidth']['down'],
                ...match ((int) $protocolSettings['version']) {
                        1 => ['obfs' => $protocolSettings['obfs']['password'] ?? null],
                        2 => [
                            'obfs' => $protocolSettings['obfs']['open'] ? $protocolSettings['obfs']['type'] : null,
                            'obfs-password' => $protocolSettings['obfs']['password'] ?? null,
                        ],
                        default => [],
                    },
            ],
            'tuic' => [
                ...$baseConfig,
                'version' => (int) $protocolSettings['version'],
                'server_port' => (int) $serverPort,
                'server_name' => $protocolSettings['tls']['server_name'],
                'congestion_control' => $protocolSettings['congestion_control'],
                'tls_settings' => data_get($protocolSettings, 'tls_settings'),
                'auth_timeout' => '3s',
                'zero_rtt_handshake' => false,
                'heartbeat' => '3s',
            ],
            'anytls' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'server_name' => $protocolSettings['tls']['server_name'],
                'padding_scheme' => $protocolSettings['padding_scheme'],
            ],
            'socks' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
            ],
            'naive' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'tls' => (int) $protocolSettings['tls'],
                'tls_settings' => $protocolSettings['tls_settings'],
            ],
            'http' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'tls' => (int) $protocolSettings['tls'],
                'tls_settings' => $protocolSettings['tls_settings'],
            ],
            'mieru' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'transport' => data_get($protocolSettings, 'transport', 'TCP'),
                'traffic_pattern' => $protocolSettings['traffic_pattern'],
                // 'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            default => [],
        };

        if (!empty($node['route_ids'])) {
            $response['routes'] = self::getRoutes($node['route_ids']);
        }

        if (!empty($node['custom_outbounds'])) {
            $response['custom_outbounds'] = $node['custom_outbounds'];
        }

        if (!empty($node['custom_routes'])) {
            $response['custom_routes'] = $node['custom_routes'];
        }

        if (!empty($node['cert_config'])) {
            $response['cert_config'] = $node['cert_config'];
        }

        return $response;
    }

    /**
     * 根据协议类型和标识获取服务器
     * @param int $serverId
     * @param string $serverType
     * @return Server|null
     */
    public static function getServer($serverId, ?string $serverType)
    {
        return Server::query()
            ->when($serverType, function ($query) use ($serverType) {
                $query->where('type', Server::normalizeType($serverType));
            })
            ->where(function ($query) use ($serverId) {
                $code = (string) $serverId;
                $query->where('code', $code);
                if (ctype_digit($code)) {
                    $query->orWhere('id', $code);
                }
            })
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [(string) $serverId])
            ->first();
    }
}
