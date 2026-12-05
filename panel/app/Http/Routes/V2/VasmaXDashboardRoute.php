<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Admin\InitialSetupController;
use App\Http\Controllers\V2\Admin\VasmaXDashboardController;
use App\Http\Controllers\VasmaXWebController;
use Illuminate\Contracts\Routing\Registrar;

final class VasmaXDashboardRoute
{
    public function map(Registrar $router): void
    {
        $adminPrefix = VasmaXWebController::adminPath();

        $router->get($adminPrefix . '/dashboard/vasmax', VasmaXDashboardController::class)
            ->middleware(['admin', 'throttle:30,1,vasmax-dashboard:']);
        $router->get($adminPrefix . '/vasmax/initial-setup', [InitialSetupController::class, 'show'])
            ->middleware(['admin', 'throttle:30,1,vasmax-setup-status:']);
        $router->post($adminPrefix . '/vasmax/initial-setup/redeem', [InitialSetupController::class, 'redeem'])
            ->middleware(['admin', 'throttle:5,1,vasmax-setup-code:', 'log']);
        $router->post($adminPrefix . '/vasmax/initial-setup/complete', [InitialSetupController::class, 'complete'])
            ->middleware(['admin', 'throttle:5,1,vasmax-setup-complete:', 'log']);
    }
}
