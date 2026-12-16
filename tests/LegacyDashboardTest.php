<?php

declare(strict_types=1);

namespace Spinto\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Spinto\SpintoServiceProvider;
use Workflow\Providers\WorkflowServiceProvider;
use Workflow\Timer;

final class LegacyDashboardTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [WorkflowServiceProvider::class, SpintoServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'database.default' => 'testing',
            'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'workflows.v1.enabled' => true,
            'workflows.storage.connection' => 'testing',
            'spinto.runtime' => 'v1',
            'spinto.path' => '/admin/workflows/',
            'spinto.show_payloads' => true,
            'spinto.show_errors' => true,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertExitCode(0);
        Gate::define('viewSpinto', fn (DashboardUser $user): bool => $user->isAdmin());
    }

    private function workflow(string $status = 'waiting', string $name = 'App\\Export'): int
    {
        return DB::table('workflows')->insertGetId([
            'class' => $name, 'status' => $status, 'arguments' => 'private-arguments', 'output' => 'private-output',
            'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(2),
        ]);
    }

    public function test_custom_mount_uses_the_host_admin_gate_for_every_resource(): void
    {
        $id = $this->workflow();
        $this->get('/spinto')->assertNotFound();
        $root = '/admin/workflows';
        $pages = ['', '/runs', '/runs/'.$id, '/api/overview', '/api/workflows', '/api/runs', '/api/runs/'.$id,
            '/assets/app.js', '/assets/app.css', '/failures', '/waiting', '/workflows', '/verification',
            '/queues', '/failed-jobs', '/failed-jobs/1', '/batches', '/batches/test', '/workers', '/traces', '/environment',
            '/reports/run/'.$id, '/reports/run/'.$id.'?format=json', '/reports/runs', '/reports/queues', '/reports/environment'];
        foreach ($pages as $suffix) {
            $this->get($root.$suffix)->assertForbidden();
        }
        $this->actingAs(new DashboardUser(['id' => 1, 'admin' => false]));
        foreach ($pages as $suffix) {
            $this->get($root.$suffix)->assertForbidden();
        }
        $this->actingAs(new DashboardUser(['id' => 2, 'admin' => true]));
        foreach ($pages as $suffix) {
            $this->get($root.$suffix)->assertOk();
        }
        $this->get($root)->assertSee('data-base="/admin/workflows"', false)
            ->assertSee('data-runtime="v1"', false)->assertSee('/admin/workflows/assets/app.js');
        $this->get($root.'/runs/'.Str::ulid())->assertNotFound();
        $this->getJson($root.'/api/runs/9999')->assertNotFound();
        $this->postJson($root.'/api/runs')->assertStatus(405);
    }

    public function test_legacy_reads_use_only_metadata_and_do_not_invent_timer_wakes_or_durations(): void
    {
        $this->actingAs(new DashboardUser(['id' => 1, 'admin' => true]));
        $this->freezeTime();
        $id = $this->workflow('failed');
        $other = $this->workflow('continued', 'App\\Archive');
        $foreign = ['stored_workflow_id' => $id];
        DB::table('workflow_logs')->insert([
            $foreign + ['index' => 0, 'class' => 'App\\Generate', 'now' => now(), 'created_at' => now()->subMinutes(9), 'result' => 'private-result'],
            $foreign + ['index' => 1, 'class' => Timer::class, 'now' => now(), 'created_at' => now()->subMinutes(7), 'result' => 'private-result'],
        ]);
        foreach ([1, 2] as $index) {
            DB::table('workflow_timers')->insert($foreign + [
                'index' => $index, 'created_at' => now()->subMinutes(10 - $index * 2),
                'stop_at' => now()->subMinutes(9 - $index * 2),
            ]);
        }
        DB::table('workflow_signals')->insert($foreign + [
            'method' => 'approve', 'arguments' => 'private-signal', 'created_at' => now()->subMinutes(4),
        ]);
        DB::table('workflow_exceptions')->insert($foreign + [
            'class' => 'App\\ExportActivity', 'exception' => 'private-exception', 'created_at' => now()->subMinutes(3),
        ]);
        DB::table('workflow_logs')->insert(['stored_workflow_id' => $other, 'index' => 0, 'class' => 'Other',
            'now' => now(), 'created_at' => now()]);

        DB::enableQueryLog();
        $api = '/admin/workflows/api';
        $this->getJson($api.'/overview?range=1h')->assertOk()->assertJsonPath('counts.total', 2)
            ->assertJsonPath('counts.continued', 1)->assertJsonPath('counts.failed', 1);
        $this->getJson($api.'/workflows?q=export')->assertJsonPath('total', 1)
            ->assertJsonPath('workflows.0.name', 'App\\Export')->assertJsonPath('workflows.0.failed', 1);
        $this->getJson($api.'/runs?status=continued')->assertJsonPath('runs.0.id', (string) $other);
        $this->getJson($api.'/runs?status=cancelled')->assertUnprocessable();
        $this->getJson($api.'/runs?workflow='.rawurlencode('App\\Export'))->assertJsonPath('total', 1);
        $this->getJson($api.'/runs?q='.$id)->assertJsonPath('total', 1)->assertJsonPath('runs.0.id', (string) $id)
            ->assertJsonPath('runs.0.error', 'Exception in ExportActivity')->assertJsonPath('runs.0.lastStep', Timer::class);
        $this->getJson($api.'/runs/'.$id.'?runtime=v2')->assertOk()->assertDontSee('private-')->assertDontSee('Other')
            ->assertJsonPath('status', 'failed')->assertJsonPath('started', null)->assertJsonPath('ended', null)
            ->assertJsonCount(4, 'steps')->assertJsonCount(6, 'events')->assertJsonPath('steps.0.name', 'App\\Generate')
            ->assertJsonPath('steps.1.status', 'fired')->assertJsonPath('steps.2.status', 'scheduled')
            ->assertJsonPath('steps.3.name', 'approve')->assertJsonPath('errors.0.type', 'Exception in ExportActivity');
        $this->getJson('/admin/workflows/reports/run/'.$id.'?format=json&sections=entries,payloads')
            ->assertOk()->assertJsonPath('payloads', 'hidden')->assertJsonCount(4, 'records.entries')->assertDontSee('private-');
        foreach (DB::getQueryLog() as $query) {
            self::assertMatchesRegularExpression('/^select/i', $query['query']);
            self::assertDoesNotMatchRegularExpression('/\b(arguments|output|exception|result|workflow_runs)\b/i', $query['query']);
        }
    }
}

final class DashboardUser extends GenericUser
{
    public function isAdmin(): bool
    {
        return $this->admin;
    }
}
