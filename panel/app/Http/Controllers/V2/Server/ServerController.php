<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Jobs\UserAliveSyncJob;
use App\Models\Server;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\CacheKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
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
        $traffic = $request->input('traffic');
        $accepted = $traffic === null ? null : app(UserService::class)->trafficFetch($node, $node->type, $traffic);

        try {
            $this->recordTelemetry($request, $node, $accepted);
        } catch (\Exception $error) {
            if ($accepted === null) {
                throw $error;
            }
            // This endpoint has no stable traffic batch ID. A failure here
            // must not ask a legacy client to resend already accepted traffic.
            Log::warning('Legacy node report telemetry failed', [
                'server_id' => $node->id,
                'exception' => $error::class,
            ]);
            return response()->json(['data' => true, 'telemetry_degraded' => true]);
        }

        return response()->json(['data' => true]);
    }

    private function recordTelemetry(Request $request, Server $node, ?int $accepted): void
    {
        $nodeType = $node->type;
        $nodeId = $node->id;
        $key = 'SERVER_' . strtoupper($nodeType);
        $now = time();
        $values = [CacheKey::get($key . '_LAST_CHECK_AT', $nodeId) => $now];
        if ($accepted !== null) {
            $values[CacheKey::get($key . '_ONLINE_USER', $nodeId)] = $accepted;
            $values[CacheKey::get($key . '_LAST_PUSH_AT', $nodeId)] = $now;
        }
        if (!Cache::putMany($values, 3600)) {
            throw new \RuntimeException('Node heartbeat cache write failed');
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
                if (!Cache::put($cacheKey, (int) $conn, $cacheTime)) {
                    throw new \RuntimeException('Node connection telemetry cache write failed');
                }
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
            if (!Cache::putMany([
                CacheKey::get($key . '_LOAD_STATUS', $nodeId) => $statusData,
                CacheKey::get('SERVER_' . strtoupper($nodeType) . '_LAST_LOAD_AT', $nodeId) => now()->timestamp,
            ], $cacheTime)) {
                throw new \RuntimeException('Node status cache write failed');
            }
        }

        // handle node metrics (Metrics)
        $metrics = $request->input('metrics');
        if (is_array($metrics) && $metrics !== [] && !ServerService::updateMetrics($node, $metrics)) {
            throw new \RuntimeException('Node metrics cache write failed');
        }
    }
}
