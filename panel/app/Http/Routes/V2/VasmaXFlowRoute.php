<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\VasmaXWebController;
use App\Http\Controllers\V2\Server\FlowJournalController;
use App\Http\Controllers\V2\VasmaXFlowStatisticsController;
use Illuminate\Contracts\Routing\Registrar;

final class VasmaXFlowRoute
{
    public function map(Registrar $router): void
    {
        $router->post('server/vasmax/flow/journal', FlowJournalController::class)
            ->middleware('throttle:240,1,vasmax-flow-journal');
        $router->post('server/vasmax/flow/compact', [FlowJournalController::class, 'compact'])
            ->middleware('throttle:60,1,vasmax-flow-compact');
        $router->get('user/devices/traffic', [VasmaXFlowStatisticsController::class, 'devices'])
            ->middleware(['user', 'throttle:60,1,vasmax-flow-devices']);

        $router->group([
            'prefix' => VasmaXWebController::adminPath(),
            'middleware' => ['admin', 'log', 'throttle:60,1,vasmax-flow-statistics'],
        ], function (Registrar $route): void {
            $route->get('vasmax/flows/domains', [VasmaXFlowStatisticsController::class, 'domains']);
            $route->get('vasmax/flows/domains/export', [VasmaXFlowStatisticsController::class, 'exportDomains'])
                ->middleware('throttle:5,1,vasmax-domain-export');
            $route->get('user/{userId}/devices/traffic', [VasmaXFlowStatisticsController::class, 'devices'])
                ->where('userId', '[1-9][0-9]{0,9}');
        });
    }
}
