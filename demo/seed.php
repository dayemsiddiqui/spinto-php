<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Spinto\Demo\SampleRuns;
use Spinto\Demo\SampleQueues;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$app = require __DIR__.'/bootstrap.php';
$console = $app->make(Kernel::class);
$console->bootstrap();
$file = __DIR__.'/sample.sqlite';
if (!file_exists($file)) {
    touch($file);
}
if (realpath(DB::connection()->getDatabaseName()) !== realpath($file)) {
    throw new RuntimeException('Demo requires its own SQLite database.');
}
if ($console->call('migrate:fresh', ['--force' => true]) !== 0) {
    throw new RuntimeException($console->output());
}
DB::statement('CREATE TABLE jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT, queue TEXT NOT NULL, payload TEXT NOT NULL,
    attempts INTEGER NOT NULL, reserved_at INTEGER, available_at INTEGER NOT NULL, created_at INTEGER NOT NULL
)');
SampleQueues::seed();
echo "Demo database ready.\n";
DB::transaction(fn () => (new SampleRuns())->seed());
echo DB::table('workflow_runs')->count()." sample runs.\n";
