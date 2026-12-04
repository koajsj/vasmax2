<?php
namespace App\Http\Routes\V1;

use App\Http\Controllers\V1\Guest\CommController;
use App\Http\Controllers\V1\Guest\TelegramController;
use Illuminate\Contracts\Routing\Registrar;

class GuestRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'guest'
        ], function ($router) {
            // Telegram
            $router->post('/telegram/webhook', [TelegramController::class, 'webhook'])->middleware('throttle:120,1,telegram-webhook');
            // Reject historical callbacks without loading a gateway or changing an order.
            $router->match(['get', 'post'], '/payment/notify/{method}/{uuid}', static fn () => abort(410));
            // Comm
            $router->get('/comm/config', [CommController::class, 'config']);
        });
    }
}
