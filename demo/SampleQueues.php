<?php

declare(strict_types=1);

namespace Spinto\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Standard Laravel queue tables for the isolated SQLite demo. No jobs are dispatched. */
final class SampleQueues
{
    public static function seed(): void
    {
        if (!config('spinto.demo') || realpath(DB::connection()->getDatabaseName()) !== realpath(__DIR__.'/sample.sqlite')) {
            throw new \RuntimeException('Queue examples require the isolated demo database.');
        }
        DB::statement('CREATE TABLE IF NOT EXISTS failed_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT UNIQUE, connection TEXT, queue TEXT,
            payload TEXT, exception TEXT, failed_at DATETIME
        )');
        DB::statement('CREATE TABLE IF NOT EXISTS job_batches (
            id TEXT PRIMARY KEY, name TEXT, total_jobs INTEGER, pending_jobs INTEGER, failed_jobs INTEGER,
            failed_job_ids TEXT, options TEXT, cancelled_at INTEGER, created_at INTEGER, finished_at INTEGER
        )');
        if (DB::table('failed_jobs')->exists() || DB::table('job_batches')->exists()) {
            return;
        }
        $failed = [];
        foreach ([
            ['RenderInvoice', 'billing', 'Invoice PDF could not be created because the template is missing.'],
            ['SendReceipt', 'mail', 'Delivery timed out after 30 seconds.'],
            ['UpdateStock', 'inventory', 'Could not read inventory for warehouse 12.'],
        ] as $i => [$name, $queue, $exception]) {
            $uuid = (string) Str::uuid();
            $failed[] = $uuid;
            DB::table('failed_jobs')->insert([
                'uuid' => $uuid, 'connection' => 'database', 'queue' => $queue,
                'payload' => json_encode(['uuid' => $uuid, 'displayName' => 'Demo\\'.$name, 'maxTries' => 3, 'timeout' => 30]),
                'exception' => $exception, 'failed_at' => now()->subMinutes(10 + $i * 13),
            ]);
        }
        foreach (['Demo · Monthly invoices', 'Demo · Product export', 'Demo · Warehouse update'] as $i => $name) {
            $done = $i === 1;
            DB::table('job_batches')->insert([
                'id' => (string) Str::uuid(), 'name' => $name, 'total_jobs' => [120, 60, 350][$i],
                'pending_jobs' => [4, 0, 17][$i], 'failed_jobs' => $done ? 0 : 1,
                'failed_job_ids' => json_encode($done ? [] : [$failed[$i]]),
                'created_at' => now()->subMinutes(12 + 14 * $i)->timestamp,
                'cancelled_at' => $i === 2 ? now()->subMinutes(30)->timestamp : null,
                'finished_at' => $done ? now()->subMinutes(22)->timestamp : null,
            ]);
        }
    }
}
