<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\VasmaXWebController;
use App\Http\Controllers\V2\Admin\Server\VasmaXAuditController as AdminVasmaXAuditController;
use App\Http\Controllers\V2\Admin\Server\VasmaXCredentialController;
use App\Http\Controllers\V2\Server\VasmaXAuditController;
use App\Http\Controllers\V2\Server\VasmaXHeartbeatController;
use App\Http\Controllers\V2\Server\VasmaXDesiredStateController;
use App\Http\Controllers\V2\Server\VasmaXTrafficController;
use App\Http\Controllers\V2\VasmaXConnectionController;
use Illuminate\Contracts\Routing\Registrar;

final class VasmaXNodeRoute
{
    public function map(Registrar $router): void
    {
        $router->post('server/vasmax/heartbeat', VasmaXHeartbeatController::class)->middleware('throttle:240,1,vasmax-heartbeat');
        $router->post('server/vasmax/audit', VasmaXAuditController::class)->middleware('throttle:240,1,vasmax-audit-upload');
        $router->post('server/vasmax/desired-state', [VasmaXDesiredStateController::class, 'fetch'])->middleware('throttle:240,1,vasmax-desired');
        $router->post('server/vasmax/apply', [VasmaXDesiredStateController::class, 'acknowledge'])->middleware('throttle:240,1,vasmax-apply');
        $router->post('server/vasmax/traffic', VasmaXTrafficController::class)->middleware('throttle:240,1,vasmax-traffic');
        $router->post('server/vasmax/connections', [VasmaXConnectionController::class, 'poll'])->middleware('throttle:240,1,vasmax-connections-node');

        $router->group([
            'prefix' => VasmaXWebController::adminPath(),
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            $router->get('server/vasmax/audit', AdminVasmaXAuditController::class)->middleware('throttle:60,1,vasmax-audit-admin');
            $router->get('server/vasmax/audit/domain', [AdminVasmaXAuditController::class, 'domainSummary'])->middleware('throttle:60,1,vasmax-audit-admin');
            $router->get('server/vasmax/audit/export', [AdminVasmaXAuditController::class, 'export'])->middleware('throttle:5,1,vasmax-audit-export');
            $path = 'server/vasmax/credentials/{serverId}';
            $serverIdPattern = '[1-9][0-9]{0,18}';
            $router->get($path, [VasmaXCredentialController::class, 'show'])->where('serverId', $serverIdPattern)->middleware('throttle:30,1,vasmax-node-credential');
            $router->post($path, [VasmaXCredentialController::class, 'provision'])->where('serverId', $serverIdPattern)->middleware('throttle:30,1,vasmax-node-credential');
            $router->post($path . '/verify', [VasmaXCredentialController::class, 'verify'])->where('serverId', $serverIdPattern)->middleware('throttle:30,1,vasmax-node-credential');
            $router->delete($path, [VasmaXCredentialController::class, 'revoke'])->where('serverId', $serverIdPattern)->middleware('throttle:30,1,vasmax-node-credential');
        });
    }
}
