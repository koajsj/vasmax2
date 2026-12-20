<?php

namespace App\Observers;

use App\Models\Server;
use App\Models\ServerRoute;
use App\Services\NodeSyncService;
use Illuminate\Support\Facades\DB;

class ServerRouteObserver
{
    public function updated(ServerRoute $route): void
    {
        $this->notifyAffectedNodes($route->id);
    }

    public function deleted(ServerRoute $route): void
    {
        $this->notifyAffectedNodes($route->id);
    }

    private function notifyAffectedNodes(int $routeId): void
    {
        DB::afterCommit(static function () use ($routeId): void {
            $nodes = Server::where('show', true)->select(['id', 'route_ids'])->lazyById(100);
            foreach ($nodes as $node) {
                if (in_array($routeId, $node->route_ids ?? [])) {
                    NodeSyncService::notifyConfigUpdated($node->id);
                }
            }
        });
    }
}
