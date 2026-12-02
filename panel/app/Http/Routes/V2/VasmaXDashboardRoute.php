<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Admin\VasmaXDashboardController;
use Illuminate\Contracts\Routing\Registrar;

final class VasmaXDashboardRoute
{
    public function map(Registrar $router): void
    {
        $adminPrefix = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));

        $router->get($adminPrefix . '/dashboard/vasmax', VasmaXDashboardController::class)
            ->middleware(['admin', 'throttle:30,1,vasmax-dashboard:']);
    }
}
