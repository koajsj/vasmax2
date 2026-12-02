<?php
namespace App\Http\Routes\V2;

use App\Http\Controllers\V1\User\UserController;
use Illuminate\Contracts\Routing\Registrar;

class UserRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'user',
            'middleware' => 'user'
        ], function ($router) {
            // User
            $router->get('/resetSecurity', [UserController::class, 'resetSecurity']);
            $router->get('/info', [UserController::class, 'info']);
            $router->get('/checkLogin', [UserController::class, 'checkLogin']);
            $router->post('/changePassword', [UserController::class, 'changePassword'])->middleware('throttle:8,1,password-change');
        });
    }
}
