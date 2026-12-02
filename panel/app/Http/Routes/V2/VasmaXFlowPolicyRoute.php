<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Admin\VasmaXFlowPolicyController;
use App\Http\Controllers\V2\Server\FlowStateController;
use App\Http\Controllers\VasmaXWebController;
use Illuminate\Contracts\Routing\Registrar;

final class VasmaXFlowPolicyRoute
{
    public function map(Registrar $router): void
    {
        $router->post('server/vasmax/flow-state', [FlowStateController::class, 'fetch'])
            ->middleware('throttle:240,1,vasmax-flow-state');
        $router->post('server/vasmax/flow-apply', [FlowStateController::class, 'acknowledge'])
            ->middleware('throttle:240,1,vasmax-flow-apply');

        $router->group([
            'prefix' => VasmaXWebController::adminPath() . '/vasmax',
            'middleware' => ['admin', 'throttle:90,1,vasmax-admin-flow-policy'],
        ], function (Registrar $router): void {
            $router->get('users/{userId}/flow-policy', [VasmaXFlowPolicyController::class, 'account'])
                ->where('userId', '[1-9][0-9]{0,9}');
            $router->get('devices/{deviceId}/flow-policy', [VasmaXFlowPolicyController::class, 'device'])
                ->where('deviceId', '[a-f0-9]{32}');
            $router->patch('devices/{deviceId}/flow-policy', [VasmaXFlowPolicyController::class, 'updateDevice'])
                ->where('deviceId', '[a-f0-9]{32}');
        });
    }
}
