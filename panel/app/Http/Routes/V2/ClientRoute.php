<?php
namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Client\AppController;
use App\Http\Middleware\SubscriptionPrivacy;
use Illuminate\Contracts\Routing\Registrar;

class ClientRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'client',
            'middleware' => [SubscriptionPrivacy::class, 'client']
        ], function ($router) {
            // App
            $router->get('/app/getConfig', [AppController::class, 'getConfig']);
            $router->get('/app/getVersion', [AppController::class, 'getVersion']);
        });
    }
}
