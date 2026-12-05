<?php
namespace App\Http\Routes\V1;

use App\Http\Controllers\V1\Passport\AuthController;
use App\Http\Controllers\V1\Passport\CommController;
use Illuminate\Contracts\Routing\Registrar;

class PassportRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'passport'
        ], function ($router) {
            // Auth
            $router->post('/auth/register', [AuthController::class, 'register']);
            $router->post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:15,1,passport-login');
            $router->post('/auth/logout', [AuthController::class, 'logout'])->middleware('throttle:60,1,passport-logout');
            $router->get('/auth/token2Login', [AuthController::class, 'token2Login'])->middleware('throttle:15,1,passport-exchange');
            $router->post('/auth/exchange', [AuthController::class, 'exchange'])->middleware('throttle:15,1,passport-exchange');
            $router->post('/auth/forget', [AuthController::class, 'forget'])->middleware('throttle:5,1,passport-recovery');
            $router->post('/auth/getQuickLoginUrl', [AuthController::class, 'getQuickLoginUrl']);
            $router->post('/auth/loginWithMailLink', [AuthController::class, 'loginWithMailLink'])->middleware('throttle:5,1,passport-recovery');
            // Comm
            $router->post('/comm/sendEmailVerify', [CommController::class, 'sendEmailVerify'])->middleware('throttle:5,1,passport-recovery');
        });
    }
}
