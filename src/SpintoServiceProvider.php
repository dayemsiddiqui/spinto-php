<?php

declare(strict_types=1);

namespace Spinto;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class SpintoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/spinto.php', 'spinto');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/spinto.php' => config_path('spinto.php')], 'spinto-config');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'spinto');

        if ($this->app->routesAreCached()) {
            return;
        }

        Route::middleware([...config('spinto.middleware'), Authorize::class])
            ->prefix(config('spinto.path'))->name('spinto.')->group(function () {
                Route::get('assets/{file}', [Dashboard::class, 'asset'])
                    ->where('file', '[a-zA-Z0-9_-]+\.(?:css|js|woff2)')->name('asset');
                Route::get('api/overview', [Dashboard::class, 'overview']);
                Route::get('api/runs', [Dashboard::class, 'runs']);
                Route::get('api/workflows', [Dashboard::class, 'workflows']);
                $detail = Route::get('api/runs/{id}', [Dashboard::class, 'detail']);
                Route::get('/', [Panel::class, 'page'])->name('home');
                Route::get('{screen}', [Panel::class, 'page'])
                    ->whereIn('screen', array_keys(Panel::NAVIGATION));
                Route::get('reports/{kind}/{id?}', [Panel::class, 'report'])
                    ->whereIn('kind', ['run', 'runs', 'waiting', 'failures', 'queues', 'environment']);
                Route::get('failed-jobs/{job}', [Panel::class, 'failedJob'])->whereNumber('job');
                Route::get('batches/{batch}', [Panel::class, 'batch'])->where('batch', '[A-Za-z0-9_-]+');
                $page = Route::get('runs/{id}', [Panel::class, 'run']);
                foreach ([$detail, $page] as $route) {
                    config('spinto.runtime') === 'v1' ? $route->whereNumber('id') : $route->whereUlid('id');
                }
            });
    }
}
