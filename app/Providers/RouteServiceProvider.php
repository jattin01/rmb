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
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('api')
                ->prefix('api/driver/v1')
                ->group(base_path('routes/api_driver.php'));

            Route::middleware('api')
                ->prefix('api/customer/v1')
                ->group(base_path('routes/api_customer.php'));

            // The mock ERP (config/erp.php): never in production.
            if (config('erp.mock.enabled') && ! app()->environment('production')) {
                Route::prefix('mock-erp/api/v1')
                    ->group(function () {
                        Route::get('{resource}', [\App\Http\Controllers\Erp\ErpMockController::class, 'index'])->name('erp.mock.index');
                    });
            }

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
