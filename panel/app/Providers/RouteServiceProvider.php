<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * This namespace is applied to your controller routes.
     *
     * In addition, it is set as the URL generator's root namespace.
     *
     * @var string
     */
    protected $namespace = 'App\Http\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        // The legacy account editor can also set passwords. Share the limit across both routes.
        RateLimiter::for('managed-password', static function (Request $request) {
            if ($request->route()->getActionMethod() === 'update'
                && !$request->filled('password') && !$request->filled('current_password')) {
                return Limit::none();
            }
            // ThrottleRequests may run before Admin selects the Sanctum guard.
            $id = $request->user('sanctum')?->id;
            return Limit::perMinute(5)->by($id === null ? 'ip:' . $request->ip() : 'user:' . $id);
        });

        if (admin_setting('force_https')) {
            resolve(\Illuminate\Routing\UrlGenerator::class)->forceScheme('https');
        }

        parent::boot();
    }

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        $this->mapApiRoutes();
        $this->mapWebRoutes();

        //
    }

    /**
     * Define the "web" routes for the application.
     *
     * These routes all receive session state, CSRF protection, etc.
     *
     * @return void
     */
    protected function mapWebRoutes()
    {
        Route::middleware('web')
            ->namespace($this->namespace)
            ->group(base_path('routes/web.php'));
    }

    /**
     * Define the "api" routes for the application.
     *
     * These routes are typically stateless.
     *
     * @return void
     */
    protected function mapApiRoutes()
    {
        // V1 路由
        $v1Prefix = self::apiPrefix(1);
        Route::group([
            'prefix' => $v1Prefix,
            'middleware' => 'api',
            'namespace' => $this->namespace
        ], function ($router) {
            foreach (glob(app_path('Http//Routes//V1') . '/*.php') as $file) {
                $this->app->make('App\\Http\\Routes\\V1\\' . basename($file, '.php'))->map($router);
            }
        });

        // V2 路由
        $v2Prefix = self::apiPrefix(2);
        Route::group([
            'prefix' => $v2Prefix,
            'middleware' => 'api',
            'namespace' => $this->namespace
        ], function ($router) {
            foreach (glob(app_path('Http//Routes//V2') . '/*.php') as $file) {
                $this->app->make('App\\Http\\Routes\\V2\\' . basename($file, '.php'))->map($router);
            }
        });

        // 兼容：如果设置了自定义前缀，同时保留默认 /api/v1 和 /api/v2 路由
        // 确保旧节点不会因为后台改了前缀而断连
        if ($v2Prefix !== '/api/v2') {
            Route::group([
                'prefix' => '/api/v1',
                'middleware' => 'api',
                'namespace' => $this->namespace
            ], function ($router) {
                foreach (glob(app_path('Http//Routes//V1') . '/*.php') as $file) {
                    $this->app->make('App\\Http\\Routes\\V1\\' . basename($file, '.php'))->map($router);
                }
            });

            Route::group([
                'prefix' => '/api/v2',
                'middleware' => 'api',
                'namespace' => $this->namespace
            ], function ($router) {
                foreach (glob(app_path('Http//Routes//V2') . '/*.php') as $file) {
                    $this->app->make('App\\Http\\Routes\\V2\\' . basename($file, '.php'))->map($router);
                }
            });
        }
    }

    public static function apiPrefix(int $version): string
    {
        $base = trim((string) admin_setting('server_api_prefix'), '/');
        return '/' . ($base === '' ? 'api' : $base) . '/v' . $version;
    }
}
