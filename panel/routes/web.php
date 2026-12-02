<?php

use App\Http\Controllers\VasmaXWebController;
use App\Services\ThemeService;
use App\Services\UpdateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;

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


Route::match(['get', 'post'], '/register', [\App\Http\Controllers\V1\Passport\AuthController::class, 'register']);

Route::get('/account', [VasmaXWebController::class, 'account'])->name('vasmax.account');

$adminPath = VasmaXWebController::adminPath();
Route::get('/' . $adminPath . '/vasmax', [VasmaXWebController::class, 'admin'])->name('vasmax.admin');

Route::get('/', function (Request $request) {
    if (admin_setting('app_url') && admin_setting('safe_mode_enable', 0)) {
        if ($request->server('HTTP_HOST') !== parse_url(admin_setting('app_url'))['host']) {
            abort(403);
        }
    }

    $theme = admin_setting('frontend_theme', 'Xboard');
    $themeService = new ThemeService();

    try {
        if (!$themeService->exists($theme)) {
            if ($theme !== 'Xboard') {
                Log::warning('Theme not found, switching to default theme', ['theme' => $theme]);
                $theme = 'Xboard';
                admin_setting(['frontend_theme' => $theme]);
            }
            $themeService->switch($theme);
        }

        if (!$themeService->getThemeViewPath($theme)) {
            throw new Exception('主题视图文件不存在');
        }

        $publicThemePath = public_path('theme/' . $theme);
        if (!File::exists($publicThemePath)) {
            $themePath = $themeService->getThemePath($theme);
            if (!$themePath || !File::copyDirectory($themePath, $publicThemePath)) {
                throw new Exception('主题初始化失败');
            }
            Log::info('Theme initialized in public directory', ['theme' => $theme]);
        }

        $renderParams = [
            'title' => admin_setting('app_name', 'Xboard'),
            'theme' => $theme,
            'version' => app(UpdateService::class)->getCurrentVersion(),
            'description' => admin_setting('app_description', 'Xboard is best'),
            'logo' => admin_setting('logo'),
            'theme_config' => $themeService->getConfig($theme)
        ];
        return view('theme::' . $theme . '.dashboard', $renderParams);
    } catch (Exception $e) {
        Log::error('Theme rendering failed', [
            'theme' => $theme,
            'error' => $e->getMessage()
        ]);
        abort(500, '主题加载失败');
    }
});

Route::get('/' . $adminPath, [VasmaXWebController::class, 'legacyAdmin']);

$subscribePath = '/' . trim((string) admin_setting('subscribe_path', 's'), '/');
Route::get($subscribePath . '/device/{device}/{token}', [\App\Http\Controllers\V1\Client\ClientController::class, 'subscribe'])
    ->where(['device' => '[0-9a-f]{32}', 'token' => '[0-9a-f]{64}'])
    ->middleware([\App\Http\Middleware\SubscriptionPrivacy::class, 'throttle:120,1,device-subscription:', 'client'])
    ->name('client.device-subscribe');

Route::get($subscribePath . '/{token}', [\App\Http\Controllers\V1\Client\ClientController::class, 'subscribe'])
    ->middleware([\App\Http\Middleware\SubscriptionPrivacy::class, 'throttle:120,1,subscription-feed:', 'client'])
    ->name('client.subscribe');
