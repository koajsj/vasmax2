<?php

namespace App\Observers;

use App\Models\Server;
use App\Services\NodeSyncService;
use Illuminate\Support\Facades\DB;

class ServerObserver
{
    public function updated(Server $server): void
    {
        if (
            $server->isDirty([
                'group_ids',
            ])
        ) {
            $serverId = $server->id;
            DB::afterCommit(fn () => NodeSyncService::notifyFullSync($serverId));
        } else if (
            $server->isDirty([
                'server_port',
                'protocol_settings',
                'type',
                'route_ids',
                'custom_outbounds',
                'custom_routes',
                'cert_config',
            ])
        ) {
            $serverId = $server->id;
            DB::afterCommit(fn () => NodeSyncService::notifyConfigUpdated($serverId));
        }
    }

    public function deleted(Server $server): void
    {
        NodeSyncService::notifyConfigUpdated($server->id);
    }
}
