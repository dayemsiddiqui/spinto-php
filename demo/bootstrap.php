<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Spinto\SpintoServiceProvider;
use Workflow\Providers\WorkflowServiceProvider;

require dirname(__DIR__).'/vendor/autoload.php';

foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views'] as $dir) {
    if (!is_dir(__DIR__.'/'.$dir)) {
        mkdir(__DIR__.'/'.$dir, 0755, true);
    }
}

$app = Application::configure(basePath: __DIR__)
    ->withProviders([WorkflowServiceProvider::class, SpintoServiceProvider::class])
    ->withRouting(using: static function () {
        Route::redirect('/', '/spinto');
    })
    ->withMiddleware()
    ->withExceptions()
    ->create();

$app->afterBootstrapping(LoadConfiguration::class, static function () {
    config([
        'app.env' => 'local',
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        'app.debug' => false,
        'app.timezone' => 'UTC',
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => __DIR__.'/sample.sqlite',
        'session.driver' => 'array',
        'cache.default' => 'array',
        'queue.default' => 'database',
        'queue.connections' => ['database' => ['driver' => 'database', 'queue' => 'default', 'table' => 'jobs', 'connection' => 'sqlite']],
        'queue.connections.database.retry_after' => 330,
        'queue.failed.driver' => 'database-uuids',
        'queue.failed.database' => 'sqlite',
        'queue.batching.database' => 'sqlite',
        'app.name' => 'Spinto demo',
        'workflows.storage.connection' => 'sqlite',
        'workflows.v1.enabled' => false,
        'spinto.path' => 'spinto',
        'spinto.middleware' => [],
        'spinto.demo' => true,
        'spinto.show_payloads' => true,
        'spinto.show_errors' => true,
        'spinto.show_queues' => true,
        'spinto.expectations' => ['ProcessOrder' => ['status' => 'completed', 'max_duration_ms' => 10000]],
    ]);
});
$app->booted(static fn () => Gate::define('viewSpinto', static fn (?object $user = null) => true));

return $app;
