<?php

namespace Hamzi\Anchor;

use Hamzi\Anchor\Console\InstallCommand;
use Hamzi\Anchor\Http\Controllers\AnchorController;
use Hamzi\Anchor\Http\Controllers\SyncController;
use Hamzi\Anchor\Http\Middleware\HandleOfflineIdempotency;
use Hamzi\Anchor\Http\Middleware\InjectAnchorScript;
use Hamzi\Anchor\Sync\SyncEngine;
use Hamzi\Anchor\Sync\SyncRegistry;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AnchorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/anchor.php',
            'anchor'
        );

        $this->app->singleton(SyncRegistry::class, function (): SyncRegistry {
            return new SyncRegistry((array) config('anchor.models', []));
        });

        $this->app->singleton(SyncEngine::class, function ($app): SyncEngine {
            return new SyncEngine($app->make(SyncRegistry::class));
        });
    }

    public function boot(Router $router): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'anchor');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/anchor.php' => config_path('anchor.php'),
            ], 'anchor-config');

            $this->publishes([
                __DIR__.'/../resources/views' => resource_path('views/vendor/anchor'),
            ], 'anchor-views');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'anchor-migrations');

            $this->commands([
                InstallCommand::class,
            ]);
        }

        if (! config('anchor.enabled', true)) {
            return;
        }

        $this->registerRoutes();
        $this->registerMiddleware($router);
    }

    protected function registerRoutes(): void
    {
        $prefix = trim((string) config('anchor.prefix', '_anchor'), '/');

        Route::prefix($prefix)
            ->name('anchor.')
            ->group(function (): void {
                Route::get('/sw.js', [AnchorController::class, 'serviceWorker'])
                    ->name('sw');

                Route::get('/client.js', [AnchorController::class, 'clientScript'])
                    ->name('client');

                Route::get('/ping', [AnchorController::class, 'ping'])
                    ->middleware('web')
                    ->name('ping');

                Route::get('/offline', [AnchorController::class, 'offline'])
                    ->name('offline');

                $syncMiddleware = (array) config('anchor.sync_middleware', ['web', 'auth']);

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
            $kernel->appendMiddlewareToGroup('web', InjectAnchorScript::class);
            $kernel->appendMiddlewareToGroup('api', HandleOfflineIdempotency::class);

            return;
        }

        $router->pushMiddlewareToGroup('web', HandleOfflineIdempotency::class);
        $router->pushMiddlewareToGroup('web', InjectAnchorScript::class);
        $router->pushMiddlewareToGroup('api', HandleOfflineIdempotency::class);
    }
}
