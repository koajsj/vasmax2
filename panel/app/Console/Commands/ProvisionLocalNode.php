<?php

namespace App\Console\Commands;

use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\Setting;
use App\Models\VasmaXNodeCredential;
use App\Support\Setting as SettingStore;
use App\Services\VasmaX\InitialSetup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProvisionLocalNode extends Command
{
    protected $signature = 'vasmax:provision-local-node {key_id} {protocol} {port} {name} {certificate} {private_key}';

    protected $description = 'Prepare the first local managed node for the VPS installer';

    public function handle(InitialSetup $setup): int
    {
        // This command has no HTTP route. Its caller captures stdout in a root-only file.
        $secret = trim((string) fgets(STDIN, 67));
        $keyId = $this->argument('key_id');
        $protocol = $this->argument('protocol');
        $port = filter_var($this->argument('port'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
        $name = $this->argument('name');
        $url = config('app.url');
        $host = config('app.web_domain');
        $origin = "https://{$host}";
        if (!Str::isUuid($keyId) || !preg_match('/\A[0-9a-f]{64}\z/', $secret)
            || !in_array($protocol, ['hysteria2', 'anytls'], true) || $port === false
            || $name === '' || mb_strlen($name) > 64 || !$host || !in_array($url, [$origin, $origin . '/'], true)) {
            $this->error('本机节点初始化参数无效。');
            return self::FAILURE;
        }

        $nodeType = $protocol === 'hysteria2' ? Server::TYPE_HYSTERIA : Server::TYPE_ANYTLS;
        $result = DB::transaction(function () use ($secret, $keyId, $nodeType, $name, $port, $host, $setup): ?array {
            $credential = VasmaXNodeCredential::query()->where('key_id', $keyId)->lockForUpdate()->first();
            $token = Setting::query()->where('name', 'server_token')->first()?->getContentValue()
                ?? config('v2board.server_token');
            if ($credential !== null) {
                // A retry must match the same installation. Never adopt or rotate another node.
                $node = Server::query()->findOrFail($credential->server_id);
                if ($credential->revoked_at !== null || !hash_equals((string) $credential->secret, $secret)
                    || $node->type !== $nodeType || $node->host !== $host || (int) $node->port !== $port
                    || (int) $node->server_port !== $port || !is_string($token) || $token === '') {
                    return null;
                }
                return [$node->id, $token];
            }

            if (Server::query()->exists()) {
                return null;
            }

            $group = new ServerGroup();
            $group->name = '个人 VPN';
            $group->saveOrFail();
            $plan = Plan::create([
                'name' => '个人 VPN',
                'group_id' => $group->id,
                'transfer_enable' => 50,
                'device_limit' => 3,
                'reset_traffic_method' => Plan::RESET_TRAFFIC_NEVER,
            ]);

            $node = Server::create([
                'type' => $nodeType,
                'name' => $name,
                'host' => $host,
                'port' => (string) $port,
                'server_port' => $port,
                'group_ids' => [(int) $group->id],
                'rate' => 1,
                'show' => true,
                'protocol_settings' => ['version' => 2, 'tls' => ['server_name' => $host, 'allow_insecure' => false]],
            ]);
            $credential = new VasmaXNodeCredential();
            $credential->server_id = $node->id;
            $credential->key_id = $keyId;
            $credential->secret = $secret;
            $credential->saveOrFail();
            $setup->register($node->id, $plan->id);

            if (!is_string($token) || $token === '') {
                $token = bin2hex(random_bytes(32));
                Setting::createOrUpdate('server_token', $token);
            }

            return [$node->id, $token];
        }, 3);

        if ($result === null) {
            $this->error('已有节点或初始化凭证发生变化，保留现有配置。');
            return self::FAILURE;
        }

        Cache::store('redis')->forget(SettingStore::CACHE_KEY);
        [$nodeId, $token] = $result;
        // JSON is also valid YAML for the Go configuration reader.
        fwrite(STDOUT, json_encode([
            'standalone' => false,
            'api_host' => $origin,
            'api_token' => $token,
            'node_id' => (int) $nodeId,
            'node_type' => $nodeType,
            'protocols' => [$protocol],
            'protocol_ports' => [$protocol => $port],
            'tls' => [
                'domain' => $host,
                'cert_file' => $this->argument('certificate'),
                'key_file' => $this->argument('private_key'),
            ],
            'node_heartbeat' => [
                'key_id' => $keyId,
                'secret_file' => '/etc/vasmax/panel-node.key',
                'flow_control' => true,
                'connection_poll_seconds' => env('VASMAX_RESOURCE_PROFILE') === 'low' ? 20 : 10,
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        return self::SUCCESS;
    }
}
