<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Admin\VasmaXOperationsController;
use App\Http\Controllers\V2\Admin\AdminRoleController;
use App\Http\Controllers\V2\Admin\Server\VasmaXMaintenanceController;
use App\Http\Controllers\V2\VasmaXConnectionController;
use App\Http\Controllers\VasmaXWebController;
use Illuminate\Contracts\Routing\Registrar;

final class VasmaXOperationsRoute
{
    public function map(Registrar $router): void
    {
        $router->get('user/connection-summary', [VasmaXConnectionController::class, 'ownSummary'])
            ->middleware(['user', 'throttle:15,1,user-connection-summary']);

        $router->group([
            'prefix' => VasmaXWebController::adminPath() . '/vasmax',
            'middleware' => ['admin', 'log', 'throttle:90,1,vasmax-admin'],
            'where' => ['id' => '[1-9][0-9]{0,9}'],
        ], function (Registrar $router): void {
            $router->get('admin-session', [AdminRoleController::class, 'session']);
            $router->get('administrators', [AdminRoleController::class, 'index']);
            $router->put('administrators/{id}', [AdminRoleController::class, 'update'])
                ->middleware('throttle:10,1,vasmax-admin-role');
            $router->get('users', [VasmaXOperationsController::class, 'users']);
            $router->get('users/{id}', [VasmaXOperationsController::class, 'user']);
            $router->patch('users/{id}', [VasmaXOperationsController::class, 'update']);
            $router->post('users/{id}/reset-traffic', [VasmaXOperationsController::class, 'resetTraffic'])
                ->middleware('throttle:10,1,vasmax-traffic-reset');
            $router->get('options', [VasmaXOperationsController::class, 'options']);
            $router->get('nodes', [VasmaXOperationsController::class, 'nodes']);
            $router->get('node-details/{id}', [VasmaXMaintenanceController::class, 'show']);
            $router->patch('node-details/{id}', [VasmaXMaintenanceController::class, 'configure'])
                ->middleware('throttle:15,1,vasmax-node-config');
            $router->post('node-details/{id}/maintenance', [VasmaXMaintenanceController::class, 'maintenance'])
                ->middleware('throttle:10,1,vasmax-node-maintenance');
            $router->get('connections', [VasmaXConnectionController::class, 'nodes']);
            $router->get('connections/lookup', [VasmaXConnectionController::class, 'lookup']);
            $router->get('connections/nodes/{id}', [VasmaXConnectionController::class, 'connections']);
            $router->post('connections/disconnect', [VasmaXConnectionController::class, 'disconnect'])
                ->middleware('throttle:10,1,vasmax-disconnect');
            $router->get('connections/disconnect/{requestId}', [VasmaXConnectionController::class, 'status'])
                ->where('requestId', '[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}');
            $router->get('devices', [VasmaXOperationsController::class, 'devices']);
            $router->get('security', [VasmaXOperationsController::class, 'security']);
            $router->get('operations', [VasmaXOperationsController::class, 'operations']);
            $router->get('settings', [VasmaXOperationsController::class, 'settings']);
            $router->put('settings', [VasmaXOperationsController::class, 'saveSettings']);
        });
    }
}
