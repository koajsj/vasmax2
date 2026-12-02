<?php

namespace App\Http\Routes\V1;

use App\Http\Controllers\V1\User\SubscriptionController;
use App\Http\Middleware\SubscriptionPrivacy;
use Illuminate\Contracts\Routing\Registrar;

class SubscriptionRoute
{
    public function map(Registrar $router): void
    {
        $router->group([
            'prefix' => 'user/subscription',
            'middleware' => [SubscriptionPrivacy::class, 'user'],
        ], function ($router) {
            $router->get('/', [SubscriptionController::class, 'show'])->middleware('throttle:60,1,subscription-center:');
            $router->post('/refresh', [SubscriptionController::class, 'show'])->middleware('throttle:15,1,subscription-refresh:');
            $router->post('/reset', [SubscriptionController::class, 'reset'])->middleware('throttle:5,1,subscription-reset:');
            $router->post('/share', [SubscriptionController::class, 'share'])->middleware('throttle:30,1,subscription-share:');
            $router->post('/qr', [SubscriptionController::class, 'qr'])->middleware('throttle:20,1,subscription-qr:');
            $router->post('/qr/download', [SubscriptionController::class, 'downloadQr'])->middleware('throttle:20,1,subscription-qr:');
        });
    }
}
