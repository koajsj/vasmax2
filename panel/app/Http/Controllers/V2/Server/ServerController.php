<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Jobs\UserAliveSyncJob;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\CacheKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\JsonResponse;

class ServerController extends Controller
{
    /**
     * server handshake api
     */
    public function handshake(Request $request): JsonResponse
    {
        $websocket = ['enabled' => false];

        if ((bool) admin_setting('server_ws_enable', false)) {
            $customUrl = trim((string) admin_setting('server_ws_url', ''));

            if ($customUrl !== '') {
                $wsUrl = rtrim($customUrl, '/');
            } else {
                $wsScheme = $request->isSecure() ? 'wss' : 'ws';
                $wsUrl = "{$wsScheme}://{$request->getHost()}:8076";
            }

            $websocket = [
                'enabled' => true,
                'ws_url' => $wsUrl,
            ];
        }

        return response()->json([
            'websocket' => $websocket
        ]);
    }

    /**
     * node report api - merge traffic + alive + status
     * POST /api/v2/server/node/report
     */
    public function report(Request $request): JsonResponse
    {
        $request->validate([
            'traffic' => 'nullable|array',
            'alive' => 'nullable|array',
            'online' => 'nullable|array',
            'online.*' => 'required|integer|min:0',
            'status' => 'nullable|array',
            'status.cpu' => 'nullable|numeric|min:0|max:100',
            'status.mem' => 'nullable|array',
            'status.mem.total' => 'nullable|integer|min:0',
            'status.mem.used' => 'nullable|integer|min:0',
            'status.swap' => 'nullable|array',
            'status.swap.total' => 'nullable|integer|min:0',
            'status.swap.used' => 'nullable|integer|min:0',
            'status.disk' => 'nullable|array',
            'status.disk.total' => 'nullable|integer|min:0',
            'status.disk.used' => 'nullable|integer|min:0',
            'metrics' => 'nullable|array',
        ]);
        $node = $request->attributes->get('node_info');
        $nodeType = $node->type;
        $nodeId = $node->id;

        Cache::put(CacheKey::get('SERVER_' . strtoupper($nodeType) . '_LAST_CHECK_AT', $nodeId), time(), 3600);

        // Handle traffic data.
        $traffic = $request->input('traffic');
        if ($traffic !== null) {
            $accepted = app(UserService::class)->trafficFetch($node, $nodeType, $traffic);
            Cache::put(CacheKey::get('SERVER_' . strtoupper($nodeType) . '_ONLINE_USER', $nodeId), $accepted, 3600);
            Cache::put(CacheKey::get('SERVER_' . strtoupper($nodeType) . '_LAST_PUSH_AT', $nodeId), time(), 3600);
        }

        // handle alive data
        $alive = $request->input('alive');
        if (is_array($alive) && !empty($alive)) {
            UserAliveSyncJob::dispatch($alive, $nodeType, $nodeId);
        }

        // handle active connections
        $online = $request->input('online');
        if (is_array($online) && !empty($online)) {
            $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);
            foreach ($online as $uid => $conn) {
                $cacheKey = CacheKey::get("USER_ONLINE_CONN_{$nodeType}_{$nodeId}", $uid);
                Cache::put($cacheKey, (int) $conn, $cacheTime);
            }
        }

        // handle node status
        $status = $request->input('status');
        if (is_array($status) && !empty($status)) {
            $statusData = [
                'cpu' => (float) ($status['cpu'] ?? 0),
                'mem' => [
                    'total' => (int) ($status['mem']['total'] ?? 0),
                    'used' => (int) ($status['mem']['used'] ?? 0),
                ],
                'swap' => [
                    'total' => (int) ($status['swap']['total'] ?? 0),
                    'used' => (int) ($status['swap']['used'] ?? 0),
                ],
                'disk' => [
                    'total' => (int) ($status['disk']['total'] ?? 0),
                    'used' => (int) ($status['disk']['used'] ?? 0),
                ],
                'updated_at' => now()->timestamp,
                'kernel_status' => $status['kernel_status'] ?? null,
            ];

            $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);
            cache([
                CacheKey::get('SERVER_' . strtoupper($nodeType) . '_LOAD_STATUS', $nodeId) => $statusData,
                CacheKey::get('SERVER_' . strtoupper($nodeType) . '_LAST_LOAD_AT', $nodeId) => now()->timestamp,
            ], $cacheTime);
        }

        // handle node metrics (Metrics)
        $metrics = $request->input('metrics');
        if (is_array($metrics) && !empty($metrics)) {
           ServerService::updateMetrics($node, $metrics);
        }

        return response()->json(['data' => true]);
    }
}
