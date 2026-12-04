<?php

namespace App\Services;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Models\VasmaXNodeCredential;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use App\Protocols\Loon;
use App\Protocols\QuantumultX;
use App\Protocols\Shadowrocket;
use App\Protocols\Shadowsocks;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
use App\Services\Plugin\HookManager;
use App\Services\VasmaX\AccountPolicy;
use App\Services\VasmaX\FlowPolicy;
use App\Services\VasmaX\TrafficLedger;
use Illuminate\Support\Facades\DB;
use App\Support\AbstractProtocol;
use App\Utils\Helper;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionCatalog
{
    private const FORMATS = [
        'general' => ['name' => '通用 Base64', 'serializer' => General::class],
        'clashmeta' => ['name' => 'Mihomo / Clash Meta', 'serializer' => ClashMeta::class],
        'sing-box' => ['name' => 'sing-box', 'serializer' => SingBox::class],
        'clash' => ['name' => 'Clash', 'serializer' => Clash::class],
        'shadowrocket' => ['name' => 'Shadowrocket', 'serializer' => Shadowrocket::class],
        'surge' => ['name' => 'Surge', 'serializer' => Surge::class],
        'stash' => ['name' => 'Stash', 'serializer' => Stash::class],
        'loon' => ['name' => 'Loon', 'serializer' => Loon::class],
        'quantumult-x' => ['name' => 'Quantumult X', 'serializer' => QuantumultX::class],
        'surfboard' => ['name' => 'Surfboard', 'serializer' => Surfboard::class],
        'shadowsocks' => ['name' => 'Shadowsocks SIP008', 'serializer' => Shadowsocks::class],
    ];

    private const PROTOCOLS = [
        Server::TYPE_VLESS => 'VLESS',
        Server::TYPE_VMESS => 'VMess',
        Server::TYPE_TROJAN => 'Trojan',
        Server::TYPE_SHADOWSOCKS => 'Shadowsocks',
        Server::TYPE_HYSTERIA => 'Hysteria',
        'hysteria2' => 'Hysteria 2',
        Server::TYPE_TUIC => 'TUIC',
        Server::TYPE_ANYTLS => 'AnyTLS',
        Server::TYPE_SOCKS => 'SOCKS',
        Server::TYPE_HTTP => 'HTTP',
        Server::TYPE_MIERU => 'Mieru',
    ];

    public static function selectionRules(): array
    {
        return [
            'format' => ['nullable', 'required_with:protocol', 'string', Rule::in(array_keys(self::FORMATS))],
            'protocol' => ['nullable', 'string', Rule::in(array_keys(self::PROTOCOLS))],
            'device' => ['nullable', 'string', 'regex:/\\A[0-9a-f]{32}\\z/'],
        ];
    }

    public function device(User $user, string $id): VasmaXDevice
    {
        return VasmaXDevice::query()->where('id', $id)->where('user_id', $user->id)
            ->whereNull('deleted_at')->whereNull('revoked_at')->firstOrFail();
    }

    public function forDeviceServers(User $user, VasmaXDevice $device, array $servers): array
    {
        $applied = DB::table('v2_vasmax_node_device_apply')->where('device_id', $device->id)
            ->where('desired_enabled', true)->where('credential_version', $device->credential_version)
            ->where('status', 'applied')->pluck('server_id')->map(fn ($id) => (int) $id)->all();
        $now = time();
        $managed = VasmaXNodeCredential::query()->whereIntegerInRaw('server_id', $applied)
            ->whereNull('revoked_at')->whereBetween('last_seen_at', [$now - 180, $now])
            ->pluck('server_id', 'server_id')->all();
        if (config('vasmax.require_flow_core')) {
            $managed = array_intersect_key($managed, FlowPolicy::subscriptionCores($user, $now, $device->id)->all());
        }
        $servers = array_filter($servers, function (array $server) use ($managed): bool {
            return isset($managed[(int) ($server['id'] ?? 0)])
                && AccountPolicy::supportsDevice((string) $this->protocolFor($server));
        });
        return array_values(array_map(function (array $server) use ($device, $user): array {
            $server['password'] = $device->credential_uuid;
            if (($server['type'] ?? null) === Server::TYPE_SOCKS) {
                $server['auth_username'] = 'user_' . $user->id . '-device_' . $device->id;
            }
            return $server;
        }, $servers));
    }

    public function status(User $user): string
    {
        return match (true) {
            $user->banned || $user->suspended_at !== null || $user->closed_at !== null => 'account_blocked',
            $user->expired_at !== null && $user->expired_at <= time() => 'expired',
            !$user->group_id || $user->transfer_enable <= 0 => 'no_subscription',
            $user->getRemainingTraffic() <= 0 || !app(TrafficLedger::class)->allows($user) => 'quota_exhausted',
            default => 'active',
        };
    }

    public function forUser(User $user, Request $request): array
    {
        $selection = $request->validate(self::selectionRules());
        $device = isset($selection['device']) ? $this->device($user, $selection['device']) : null;
        $status = $this->status($user);
        $metadata = [
            'account' => ['id' => $user->id, 'username' => $user->username, 'email' => $user->email],
            'expired_at' => $user->expired_at,
            'used_bytes' => $user->getTotalUsedTraffic(),
            'quota_bytes' => $user->transfer_enable,
            'remaining_bytes' => $user->getRemainingTraffic(),
            'registered_devices' => VasmaXDevice::where('user_id', $user->id)->whereNull('deleted_at')->count(),
            'subscription_updated_at' => $user->subscription_updated_at,
            'last_login_at' => $user->last_login_at,
            'period_traffic' => app(TrafficLedger::class)->summary($user),
        ];
        $url = $status === 'active' ? ($device ? $this->deviceUrl($user, $device) : $this->baseUrl($user)) : null;
        if ($status === 'active' && $url === null) {
            $status = 'https_required';
        }
        if ($status !== 'active') {
            return $metadata + [
                'status' => $status,
                'subscribe_url' => null,
                'node_count' => 0,
                'formats' => [],
                'groups' => [],
            ];
        }

        $servers = $this->serversFor($user, $request);
        if ($device) {
            $servers = $this->forDeviceServers($user, $device, $servers);
            if ($servers === []) {
                return $metadata + ['status' => 'device_pending', 'device_id' => $device->id,
                    'subscribe_url' => null, 'node_count' => 0, 'formats' => [], 'groups' => []];
            }
            $user = clone $user;
            $user->uuid = $device->credential_uuid;
        }
        $summary = $this->summarize($user, $servers, $url);
        if ($summary['node_count'] === 0) {
            $status = 'no_nodes';
            $summary['subscribe_url'] = null;
        }
        return $metadata + ['status' => $status, 'device_id' => $device?->id] + $summary;
    }

    public function serversFor(User $user, Request $request): array
    {
        $servers = ServerService::getAvailableServers($user);
        $socks = array_column(array_filter($servers, fn (array $server): bool => $server['type'] === Server::TYPE_SOCKS), 'id');
        if ($socks !== []) {
            $managed = config('vasmax.require_flow_core') ? array_fill_keys($socks, true)
                : $this->signedSocksNodes($user, $socks);
            foreach ($servers as $index => $server) {
                if (isset($managed[$server['id']]) && $server['type'] === Server::TYPE_SOCKS) {
                    $servers[$index]['auth_username'] = 'user_' . $user->id;
                }
            }
        }
        return HookManager::filter('client.subscribe.servers', $servers, $user, $request);
    }

    private function signedSocksNodes(User $user, array $serverIds): array
    {
        $now = time();
        return DB::table('v2_vasmax_node_account_apply as applied')
            ->join('v2_vasmax_node_credentials as credentials', 'credentials.server_id', '=', 'applied.server_id')
            ->whereIntegerInRaw('applied.server_id', $serverIds)
            ->where('applied.user_id', $user->id)->where('applied.desired_enabled', true)
            ->where('applied.status', 'applied')->whereNull('credentials.revoked_at')
            ->whereBetween('credentials.last_seen_at', [$now - 180, $now])
            ->pluck('applied.server_id', 'applied.server_id')->all();
    }

    public function summarize(User $user, array $servers, string $subscribeUrl): array
    {
        $groups = [];
        $formats = [];
        $includedNodes = [];
        $shareable = [];

        foreach (self::FORMATS as $format => $definition) {
            $formatServers = $this->makeProtocol($format, $user, $servers)->getExportableServers();
            $formatGroups = [];

            foreach ($formatServers as $server) {
                $protocol = $this->protocolFor($server);
                if ($protocol === null) {
                    continue;
                }

                $nodeId = $server['id'] ?? hash('sha256', serialize($server));
                $includedNodes[$nodeId] = true;
                if ($format === 'general' && isset($server['id'])) {
                    $shareable[$protocol][$nodeId] = true;
                }
                $groups[$protocol]['nodes'][$nodeId] = [
                    'id' => $server['id'] ?? null,
                    'name' => $server['name'] ?? '',
                ];
                $formatGroups[$protocol][$nodeId] = true;
            }

            if ($formatGroups === []) {
                continue;
            }

            $formats[] = [
                'id' => $format,
                'name' => $definition['name'],
                'url' => $this->link($subscribeUrl, $format),
                'node_count' => array_sum(array_map('count', $formatGroups)),
            ];

            foreach ($formatGroups as $protocol => $nodes) {
                $groups[$protocol]['formats'][] = [
                    'id' => $format,
                    'name' => $definition['name'],
                    'url' => $this->link($subscribeUrl, $format, $protocol),
                    'node_count' => count($nodes),
                ];
            }
        }

        $orderedGroups = [];
        foreach (self::PROTOCOLS as $protocol => $name) {
            if (isset($groups[$protocol])) {
                $orderedGroups[] = [
                    'id' => $protocol,
                    'name' => $name,
                    'node_count' => count($groups[$protocol]['nodes']),
                    'nodes' => array_values(array_map(
                        fn (array $node): array => $node + ['shareable' => isset($shareable[$protocol][$node['id']])],
                        $groups[$protocol]['nodes'],
                    )),
                    'formats' => $groups[$protocol]['formats'],
                ];
            }
        }

        return [
            'subscribe_url' => $subscribeUrl,
            'node_count' => count($includedNodes),
            'formats' => $formats,
            'groups' => $orderedGroups,
        ];
    }

    public function makeProtocol(
        string $format,
        User $user,
        array $servers,
        ?string $clientName = null,
        ?string $clientVersion = null
    ): AbstractProtocol {
        $serializer = $this->serializer($format);
        return new $serializer($user, $servers, $clientName, $clientVersion);
    }

    public function serializer(string $format): string
    {
        return self::FORMATS[$format]['serializer'];
    }

    public function selection(?string $protocol): Closure
    {
        return function (array $server) use ($protocol): bool {
            $actual = $this->protocolFor($server);
            return $actual !== null && ($protocol === null || $actual === $protocol);
        };
    }

    public static function deviceFeedToken(User $user, VasmaXDevice $device): string
    {
        return hash_hmac('sha256', implode(':', [
            'vasmax-device-subscription-v1', $user->id, $user->token, $device->id, $device->credential_version,
        ]), (string) config('app.key'));
    }

    public function deviceUrl(User $user, VasmaXDevice $device): ?string
    {
        $path = route('client.device-subscribe', [
            'device' => $device->id, 'token' => self::deviceFeedToken($user, $device),
        ], false);
        $base = $this->applicationBase();
        return $base === null ? null : rtrim($base, '/') . $path;
    }

    public function baseUrl(User $user): ?string
    {
        $configured = array_map('trim', explode(',', (string) admin_setting('subscribe_url', '')));
        $configured[] = $this->applicationBase();
        foreach ($configured as $entry) {
            if (!is_string($entry) || $entry === '') {
                continue;
            }
            $base = Helper::replaceByPattern($entry);
            if ($this->validFeedUrl($base, baseOnly: true)) {
                $url = Helper::getSubscribeUrl($user->token, $base);
                if (is_string($url) && $this->validFeedUrl($url)) {
                    return $url;
                }
            }
        }
        return null;
    }

    private function applicationBase(): ?string
    {
        $configured = [(string) admin_setting('app_url'), (string) config('app.url')];
        if (!app()->environment('production')) {
            $configured[] = url('/');
        }
        foreach ($configured as $base) {
            if ($this->validFeedUrl($base, baseOnly: true)) {
                return $base;
            }
        }
        return null;
    }

    private function validFeedUrl(string $url, bool $baseOnly = false): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || str_contains($url, "\\")) {
            return false;
        }
        $parts = parse_url($url);
        $schemes = app()->environment('production') ? ['https'] : ['https', 'http'];
        return is_array($parts) && isset($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
            && in_array(strtolower($parts['scheme'] ?? ''), $schemes, true)
            && (!$baseOnly || (!isset($parts['query']) && !isset($parts['fragment'])));
    }

    public function link(string $url, string $format, ?string $protocol = null): string
    {
        [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        $query = http_build_query(array_filter(['format' => $format, 'protocol' => $protocol]), '', '&', PHP_QUERY_RFC3986);
        return $base . (str_contains($base, '?') ? '&' : '?') . $query . ($fragment === null ? '' : '#' . $fragment);
    }

    private function protocolFor(array $server): ?string
    {
        $type = $server['type'] ?? '';
        if ($type === Server::TYPE_HYSTERIA) {
            return match ((int) data_get($server, 'protocol_settings.version', 1)) {
                1 => Server::TYPE_HYSTERIA,
                2 => 'hysteria2',
                default => null,
            };
        }

        return array_key_exists($type, self::PROTOCOLS) ? $type : null;
    }
}
