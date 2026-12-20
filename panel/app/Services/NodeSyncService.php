<?php

namespace App\Services;

use App\Models\Server;
use App\Models\User;
use App\Services\VasmaX\AccountPolicy;
use App\Services\VasmaX\FlowPolicy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class NodeSyncService
{
    /**
     * Check if node has active WS connection
     */
    private static function isNodeOnline(int $nodeId): bool
    {
        return (bool) Cache::get("node_ws_alive:{$nodeId}");
    }

    public static function notifyConfigUpdated(int $nodeId, bool $includeUsers = false): void
    {
        if (!self::isNodeOnline($nodeId)) {
            return;
        }
        $node = Server::find($nodeId);
        if (!$node) {
            return;
        }

        self::push($nodeId, 'sync.config', ['config' => ServerService::buildNodeConfig($node)]);
        if ($includeUsers) {
            self::push($nodeId, 'sync.users', ['users' => ServerService::getAvailableUsers($node)->toArray()]);
        }
    }

    /**
     * Push user changes (add/remove) to affected nodes
     */
    public static function notifyUserChanged(User $user): void
    {
        if (!$user->group_id)
            return;

        $servers = Server::inGroup((int) $user->group_id)->get();
        foreach ($servers as $server) {
            if (!self::isNodeOnline($server->id))
                continue;

            if (!FlowPolicy::requiresManagedFlow($user) && ServerService::allowsLegacyPull($server)
                && !$user->proxyAccessBlocked() && $user->getRemainingTraffic() > 0 && AccountPolicy::permits($user, $server)) {
                $rate = AccountPolicy::rateLimits($user)['total_mbps'];
                self::push($server->id, 'sync.user.delta', [
                    'action' => 'add',
                    'users' => [
                        [
                            'id' => $user->id,
                            'uuid' => $user->uuid,
                            'speed_limit' => $rate ?: null,
                            'device_limit' => $user->device_limit,
                        ]
                    ],
                ]);
            } else {
                self::push($server->id, 'sync.user.delta', [
                    'action' => 'remove',
                    'users' => [['id' => $user->id]],
                ]);
            }
        }
    }

    /**
     * Push user removal from a specific group's nodes
     */
    public static function notifyUserRemovedFromGroup(int $userId, int $groupId): void
    {
        foreach (Server::inGroup($groupId)->pluck('id') as $nodeId) {
            if (!self::isNodeOnline($nodeId)) {
                continue;
            }
            self::push($nodeId, 'sync.user.delta', [
                'action' => 'remove',
                'users' => [['id' => $userId]],
            ]);
        }
    }

    /**
     * Publish a push command to Redis — picked up by the Workerman WS server
     */
    private static function push(int $nodeId, string $event, array $data): void
    {
        try {
            Redis::publish('node:push', json_encode([
                'node_id' => $nodeId,
                'event' => $event,
                'data' => $data,
            ], JSON_THROW_ON_ERROR));
        } catch (\Throwable $e) {
            Log::warning('[NodePush] Redis publish failed', [
                'node_id' => $nodeId,
                'event' => $event,
                'exception' => $e::class,
            ]);
        }
    }
}
