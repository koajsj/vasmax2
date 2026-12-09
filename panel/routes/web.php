<?php

use App\Http\Controllers\Portal\DashboardController;
use App\Http\Controllers\Portal\DeviceController;
use App\Http\Controllers\Portal\SessionController;
use App\Http\Controllers\Portal\RegistrationController;
use App\Http\Controllers\Portal\SubscriptionController;
use App\Http\Controllers\VasmaXWebController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/


Route::middleware('portal')->group(function (): void {
    Route::get('/register', [RegistrationController::class, 'show'])
        ->middleware('throttle:30,1,invite-form')->name('portal.register');
    Route::post('/register', [RegistrationController::class, 'store'])
        ->middleware('throttle:5,1,invite-register')->name('portal.register.store');
    Route::get('/', [DashboardController::class, 'show'])->name('portal.home');
    Route::get('/account', [DashboardController::class, 'show'])->name('portal.account');

    Route::prefix('account')->name('portal.')->group(function (): void {
        Route::post('login', [SessionController::class, 'login'])->middleware('throttle:15,1,passport-login')->name('login');
        Route::post('exchange', [SessionController::class, 'exchange'])->middleware('throttle:15,1,passport-exchange')->name('exchange');
        Route::post('logout', [SessionController::class, 'logout'])->middleware('throttle:60,1,passport-logout')->name('logout');
        Route::post('password', [SessionController::class, 'password'])->middleware('throttle:8,1,password-change')->name('password');
        Route::post('subscription/link', [SubscriptionController::class, 'link'])
            ->middleware('throttle:30,1,subscription-share')->name('subscription.link');
        Route::post('subscription/reset', [SubscriptionController::class, 'reset'])
            ->middleware('throttle:5,1,subscription-reset')->name('subscription.reset');

        Route::prefix('devices')->name('devices.')->middleware('throttle:60,1,device-registry')->group(function (): void {
            Route::post('/', [DeviceController::class, 'store'])->name('store');
            Route::patch('{deviceId}', [DeviceController::class, 'rename'])->where('deviceId', '[0-9a-f]{32}')->name('rename');
            Route::put('{deviceId}/state', [DeviceController::class, 'state'])->where('deviceId', '[0-9a-f]{32}')->name('state');
            Route::post('{deviceId}/rotate', [DeviceController::class, 'rotate'])->where('deviceId', '[0-9a-f]{32}')->name('rotate');
            Route::delete('{deviceId}', [DeviceController::class, 'destroy'])->where('deviceId', '[0-9a-f]{32}')->name('destroy');
        });
    });
});
Route::get('/admin/', [VasmaXWebController::class, 'admin'])->name('vasmax.admin');

$adminPath = VasmaXWebController::adminPath();
Route::get('/' . $adminPath . '/vasmax', [VasmaXWebController::class, 'admin']);
if ($adminPath !== 'admin') {
    Route::get('/' . $adminPath, static fn () => new \Illuminate\Http\RedirectResponse(
        '/admin/', 302, ['Cache-Control' => 'no-store']
    ));
}

$subscribePath = '/' . trim((string) admin_setting('subscribe_path', 's'), '/');
Route::get($subscribePath . '/device/{device}/{token}', [\App\Http\Controllers\V1\Client\ClientController::class, 'subscribe'])
    ->where(['device' => '[0-9a-f]{32}', 'token' => '[0-9a-f]{64}'])
    ->middleware([\App\Http\Middleware\SubscriptionPrivacy::class, 'throttle:120,1,device-subscription:', 'client'])
    ->name('client.device-subscribe');

Route::get($subscribePath . '/{token}', [\App\Http\Controllers\V1\Client\ClientController::class, 'subscribe'])
    ->middleware([\App\Http\Middleware\SubscriptionPrivacy::class, 'throttle:120,1,subscription-feed:', 'client'])
    ->name('client.subscribe');
