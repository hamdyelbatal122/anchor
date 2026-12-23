<?php

namespace Hamzi\Mooring;

use Hamzi\Mooring\Console\InstallCommand;
use Hamzi\Mooring\Http\Controllers\MooringController;
use Hamzi\Mooring\Http\Controllers\SyncController;
use Hamzi\Mooring\Http\Middleware\HandleOfflineIdempotency;
use Hamzi\Mooring\Http\Middleware\InjectMooringScript;
use Hamzi\Mooring\Sync\SyncEngine;
use Hamzi\Mooring\Sync\SyncRegistry;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class MooringServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/mooring.php',
            'mooring'
        );

        $this->app->singleton(SyncRegistry::class, function (): SyncRegistry {
            return new SyncRegistry((array) config('mooring.models', []));
        });

        $this->app->singleton(SyncEngine::class, function ($app): SyncEngine {
            return new SyncEngine($app->make(SyncRegistry::class));
        });
    }

    public function boot(Router $router): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'mooring');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/mooring.php' => config_path('mooring.php'),
            ], 'mooring-config');

            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/mooring'),
            ], 'mooring-views');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'mooring-migrations');

            $this->commands([
                InstallCommand::class,
            ]);
        }

        if (! config('mooring.enabled', true)) {
            return;
        }

        $this->registerRoutes();
        $this->registerMiddleware($router);
    }

    protected function registerRoutes(): void
    {
        $prefix = trim((string) config('mooring.prefix', '_mooring'), '/');

        Route::prefix($prefix)
            ->name('mooring.')
            ->group(function (): void {
                Route::get('/sw.js', [MooringController::class, 'serviceWorker'])
                    ->name('sw');

                Route::get('/client.js', [MooringController::class, 'clientScript'])
                    ->name('client');

                Route::get('/ping', [MooringController::class, 'ping'])
                    ->middleware('web')
                    ->name('ping');

                Route::get('/offline', [MooringController::class, 'offline'])
                    ->name('offline');

                $syncMiddleware = (array) config('mooring.sync_middleware', ['web', 'auth']);

                Route::get('/sync/pull', [SyncController::class, 'pull'])
                    ->middleware($syncMiddleware)
                    ->name('sync.pull');

                Route::post('/sync/push', [SyncController::class, 'push'])
                    ->middleware($syncMiddleware)
                    ->name('sync.push');
            });
    }

    protected function registerMiddleware(Router $router): void
    {
        $kernel = $this->app->make(Kernel::class);

        if (method_exists($kernel, 'appendMiddlewareToGroup')) {
            $kernel->appendMiddlewareToGroup('web', HandleOfflineIdempotency::class);
            $kernel->appendMiddlewareToGroup('web', InjectMooringScript::class);
            $kernel->appendMiddlewareToGroup('api', HandleOfflineIdempotency::class);

            return;
        }

        $router->pushMiddlewareToGroup('web', HandleOfflineIdempotency::class);
        $router->pushMiddlewareToGroup('web', InjectMooringScript::class);
        $router->pushMiddlewareToGroup('api', HandleOfflineIdempotency::class);
    }
}
