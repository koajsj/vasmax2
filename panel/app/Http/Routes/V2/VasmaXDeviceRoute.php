<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\VasmaXDeviceController;
use Illuminate\Contracts\Routing\Registrar;

final class VasmaXDeviceRoute
{
    public function map(Registrar $router): void
    {
        $deviceIdPattern = '[0-9a-f]{32}';
        $router->group([
            'prefix' => 'user/devices',
            'middleware' => ['user', 'throttle:60,1,device-registry'],
            'where' => ['deviceId' => $deviceIdPattern],
        ], $this->deviceRoutes(...));

        $adminPrefix = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        $router->group([
            'prefix' => $adminPrefix . '/user/{userId}/devices',
            'middleware' => ['admin', 'log', 'throttle:60,1,admin-device-registry'],
            'where' => ['userId' => '[1-9][0-9]{0,9}', 'deviceId' => $deviceIdPattern],
        ], $this->deviceRoutes(...));
    }

    private function deviceRoutes(Registrar $router): void
    {
        $router->get('/', [VasmaXDeviceController::class, 'index']);
        $router->post('/', [VasmaXDeviceController::class, 'store']);
        $router->patch('{deviceId}', [VasmaXDeviceController::class, 'rename']);
        $router->put('{deviceId}/state', [VasmaXDeviceController::class, 'setEnabled']);
        $router->delete('{deviceId}', [VasmaXDeviceController::class, 'destroy']);
        $router->post('{deviceId}/rotate', [VasmaXDeviceController::class, 'rotate']);
    }
}
