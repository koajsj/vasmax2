<?php
namespace App\Http\Routes\V1;

use App\Http\Controllers\V1\Client\AppController;
use App\Http\Controllers\V1\Client\ClientController;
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
            // Client
            $router->get('/subscribe', [ClientController::class, 'subscribe'])
                ->middleware('throttle:120,1,subscription-feed:')
                ->name('client.subscribe.legacy');
            // App
            $router->get('/app/getConfig', [AppController::class, 'getConfig']);
            $router->get('/app/getVersion', [AppController::class, 'getVersion']);
        });
    }
}
