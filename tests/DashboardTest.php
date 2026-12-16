<?php

declare(strict_types=1);

namespace Spinto\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Spinto\Demo\ReviewOrder;
use Spinto\SpintoServiceProvider;
use Workflow\V2\WorkflowStub;
use Workflow\Providers\WorkflowServiceProvider;
use Workflow\Serializers\Avro;

final class DashboardTest extends TestCase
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
            'workflows.v1.enabled' => false,
            'workflows.storage.connection' => 'testing',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertExitCode(0);
    }

    private const VISIT = ['X-Spinto' => 'true'];
    private const OVERVIEW = self::VISIT + [
        'X-Inertia-Partial-Component' => 'Overview', 'X-Inertia-Partial-Data' => 'overview',
    ];

    private function allow(): void
    {
        Gate::define('viewSpinto', static fn (?object $user = null) => true);
    }

    private function runRow(array $changes = []): string
    {
        $id = (string) Str::ulid();
        DB::table('workflow_runs')->insert($changes + [
            'id' => $id, 'workflow_instance_id' => 'instance-'.$id, 'run_number' => 1,
            'workflow_class' => 'App\\Order', 'workflow_type' => 'Order', 'status' => 'completed',
            'created_at' => now()->subMinutes(12), 'started_at' => now()->subMinutes(12),
        ]);

        return $id;
    }

    public function test_gate_is_required_for_shell_data_and_assets(): void
    {
        foreach (['', '/runs', '/api/overview', '/api/runs', '/api/workflows', '/assets/app.js'] as $suffix) {
            $this->get('/spinto'.$suffix)->assertForbidden();
        }
        $this->allow();
        $this->get('/spinto')->assertOk()->assertSee('/spinto/assets/app.js');
        $this->get('/spinto/assets/app.css')->assertOk();
        $this->get('/spinto/assets/composer.json')->assertNotFound();
        $this->postJson('/spinto/api/runs')->assertStatus(405);
    }

    public function test_all_resources_share_the_runtime_namespace_boundary(): void
    {
        $this->allow();
        $public = $this->runRow(['namespace' => 'default']);
        $this->runRow();
        $private = $this->runRow(['namespace' => 'private', 'workflow_type' => 'SecretFlow']);
        $this->getJson('/spinto/api/runs')->assertJsonPath('total', 2)->assertDontSee($private);
        $this->getJson('/spinto/api/overview')->assertJsonPath('counts.total', 2)->assertDontSee($private);
        $this->getJson('/spinto/api/workflows')->assertJsonPath('total', 1)->assertDontSee('SecretFlow');
        $this->getJson('/spinto/api/runs/'.$private)->assertNotFound();
        foreach (['runs', 'workflows', 'traces', 'reports/runs?format=json'] as $route) {
            $this->getJson('/spinto/'.$route, self::VISIT)->assertOk()->assertDontSee($private)->assertDontSee('SecretFlow');
        }
        $this->getJson('/spinto/runs/'.$private, self::VISIT)->assertJsonPath('props.detail', null);
        $this->getJson('/spinto/reports/run/'.$private.'?format=json')->assertNotFound();
        $this->getJson('/spinto', self::OVERVIEW)->assertJsonPath('props.overview.value.stats.5.value', 2)->assertDontSee('SecretFlow');
        config(['workflows.v2.namespaces' => ['private']]);
        $this->getJson('/spinto/api/runs/'.$public)->assertNotFound();
        $this->getJson('/spinto/api/runs/'.$private)->assertOk();
        config(['workflows.v2.namespaces' => []]);
        $this->getJson('/spinto/api/overview')->assertJsonPath('counts.total', 0);
    }

    public function test_buckets_and_drilldowns_count_the_same_runs_without_writes(): void
    {
        $this->allow();
        $this->freezeTime();
        $this->runRow(['status' => 'failed']);
        $this->runRow(['status' => 'waiting', 'created_at' => now()->subHour()->format('Y-m-d H:i:s.u')]);
        $this->runRow(['created_at' => now()->subHour()->subSecond()]);
        $this->runRow(['created_at' => now()->addMinute()]);
        DB::enableQueryLog();
        $overview = $this->getJson('/spinto/api/overview?range=1h')->assertOk()
            ->assertJsonPath('counts.total', 2)->assertJsonPath('counts.failed', 1)
            ->assertJsonCount(60, 'buckets')->json();
        self::assertSame(2, array_sum(array_column($overview['buckets'], 'total')));
        self::assertSame(1, array_sum(array_column($overview['buckets'], 'failed')));
        $this->getJson('/spinto/api/runs?range=1h&status=waiting')->assertJsonPath('total', 1);
        $this->getJson('/spinto/api/runs/'.$overview['runs'][0]['id'])->assertOk();
        $this->getJson('/spinto/api/workflows')->assertOk();
        foreach (DB::getQueryLog() as $query) {
            self::assertMatchesRegularExpression('/^select/i', $query['query']);
        }
    }

    public function test_filter_search_pagination_and_input_validation(): void
    {
        $this->allow();
        for ($i = 0; $i < 26; $i++) {
            $this->runRow();
        }
        $id = $this->runRow(['workflow_type' => 'Billing', 'status' => 'failed']);
        $this->getJson('/spinto/api/runs?page=2')->assertJsonCount(2, 'runs');
        $this->getJson('/spinto/api/runs?q=bill&status=failed')->assertJsonPath('runs.0.id', $id);
        $this->getJson('/spinto/api/runs?workflow=Order')->assertJsonPath('total', 26);
        $this->getJson('/spinto/api/runs?status=unknown')->assertUnprocessable();
        $this->getJson('/spinto/api/runs?page=-1')->assertUnprocessable();
        $this->getJson('/spinto/api/overview?range=2d')->assertUnprocessable();
    }

    public function test_sensitive_data_is_projected_before_transmission(): void
    {
        $this->allow();
        $id = $this->runRow(['payload_codec' => 'avro', 'arguments' => Avro::serialize([[
            'order' => 99, 'nested' => ['apiKey' => 'not-for-display'], 'note' => 'Bearer hide-this',
            'custom' => 'hide-this-too',
        ]]), 'output' => 'invalid-raw-data']);
        DB::table('workflow_failures')->insert([
            'id' => (string) Str::ulid(), 'workflow_run_id' => $id, 'source_kind' => 'run',
            'source_id' => $id, 'propagation_kind' => 'unhandled', 'exception_class' => 'RuntimeException',
            'file' => '/internal/path', 'message' => 'Email someone@example.invalid', 'trace_preview' => 'trace-private',
        ]);
        $this->getJson('/spinto/api/runs/'.$id)->assertOk()->assertJsonStructure(['input' => ['notice']])
            ->assertDontSee('someone@')->assertDontSee('invalid-raw-data')->assertDontSee('not-for-display');
        config(['spinto.show_payloads' => true, 'spinto.redact_keys' => ['custom']]);
        $this->getJson('/spinto/api/runs/'.$id)->assertOk()->assertJsonPath('input.value.0.order', 99)
            ->assertJsonPath('input.value.0.nested.apiKey', '[redacted]')
            ->assertDontSee('not-for-display')->assertDontSee('hide-this')->assertDontSee('trace-private')
            ->assertDontSee('invalid-raw-data')->assertDontSee('/internal/path');
    }

    public function test_a_scheduled_timer_does_not_imply_a_wake(): void
    {
        $this->allow();
        $id = $this->runRow(['status' => 'waiting']);
        DB::table('workflow_run_timers')->insert([
            'id' => (string) Str::ulid(), 'workflow_run_id' => $id, 'sequence' => 1,
            'status' => 'pending', 'delay_seconds' => 60, 'fire_at' => now()->subMinute(),
        ]);
        $this->getJson('/spinto/api/runs/'.$id)->assertJsonPath('steps.0.status', 'scheduled')
            ->assertJsonPath('steps.0.ended', null);
        DB::table('workflow_run_timers')->update(['status' => 'fired', 'fired_at' => now()]);
        $this->getJson('/spinto/api/runs/'.$id)->assertJsonPath('steps.0.status', 'fired');
    }

    public function test_real_worker_runs_parallel_activities_then_resolves_an_approval(): void
    {
        $this->allow();
        config([
            'spinto.show_payloads' => true,
            'queue.default' => 'database',
            'queue.connections.database.connection' => 'testing',
            'queue.connections.database.retry_after' => 330,
            'queue.failed.driver' => 'null',
        ]);
        DB::statement('CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT, queue TEXT NOT NULL, payload TEXT NOT NULL,
            attempts INTEGER NOT NULL, reserved_at INTEGER, available_at INTEGER NOT NULL, created_at INTEGER NOT NULL
        )');
        // PHP before 8.4 cannot switch workflow fibers inside PendingCommand's destructor.
        $drain = fn () => $this->artisan('queue:work', [
            '--stop-when-empty' => true, '--sleep' => 0, '--timeout' => 0, '--max-time' => 10, '--tries' => 1,
        ])->assertExitCode(0)->run();
        $workflow = WorkflowStub::make(ReviewOrder::class);
        $workflow->start(['A', 'B']);
        $id = $workflow->currentRunId();
        $drain();
        $waiting = $this->getJson('/spinto/api/runs/'.$id)->assertOk()->assertJsonPath('status', 'waiting')
            ->assertJsonPath('steps.2.name', 'approve')->assertJsonPath('steps.2.status', 'waiting')
            ->assertJsonPath('steps.2.ended', null)->assertJsonPath('steps.0.attempts.0.status', 'completed')->json();
        self::assertNotEmpty($waiting['steps'][0]['group']);
        self::assertSame($waiting['steps'][0]['group'], $waiting['steps'][1]['group']);
        $this->getJson('/spinto/runs/'.$id.'?entry='.$waiting['steps'][2]['id'], self::VISIT)
            ->assertJsonPath('props.selected', $waiting['steps'][2]['id'])
            ->assertJsonPath('props.detail.graph.nodes.1.column', 1)->assertJsonPath('props.detail.graph.nodes.2.column', 1)
            ->assertJsonPath('props.detail.graph.nodes.2.lane', 1)->assertJsonPath('props.detail.waits.0.state', 'waiting')
            ->assertJsonCount(2, 'props.attempts.value.activityTries')->assertJsonCount(0, 'props.attempts.value.jobAttempts');
        $this->getJson('/spinto/traces', self::VISIT)->assertJsonCount(2, 'props.rows.value.items')
            ->assertJsonPath('props.rows.value.items.0.runId', $id);
        WorkflowStub::loadRun($id)->signal('approve');
        $drain();
        $this->getJson('/spinto/api/runs/'.$id)->assertJsonPath('status', 'completed')
            ->assertJsonPath('steps.2.status', 'resolved')->assertJsonPath('output.value.approved', true)
            ->assertJsonPath('output.value.stock.1.sku', 'B');
        $this->getJson('/spinto/runs/'.$id, self::VISIT)->assertJsonPath('props.detail.waits.0.state', 'resumed')
            ->assertJsonPath('props.detail.output.value.json.approved', true);
        $this->getJson('/spinto/api/runs?status=waiting')->assertJsonPath('total', 0);
    }

    public function test_retry_details_follow_the_recorded_attempt_and_respect_error_privacy(): void
    {
        $this->allow();
        $id = $this->runRow(['output' => str_repeat('x', 65537)]);
        $step = (string) Str::ulid();
        $attempt = (string) Str::ulid();
        DB::table('activity_executions')->insert([
            'id' => $step, 'workflow_run_id' => $id, 'activity_class' => 'CheckPayment',
            'activity_type' => 'CheckPayment', 'sequence' => 1, 'status' => 'pending',
        ]);
        DB::table('activity_attempts')->insert([
            'id' => $attempt, 'workflow_run_id' => $id, 'activity_execution_id' => $step,
            'attempt_number' => 1, 'started_at' => now(), 'status' => 'failed',
        ]);
        DB::table('workflow_history_events')->insert([
            'id' => (string) Str::ulid(), 'workflow_run_id' => $id, 'event_type' => 'ActivityRetryScheduled',
            'sequence' => 1, 'recorded_at' => now(), 'payload' => json_encode([
                'activity_attempt_id' => $attempt, 'retry_backoff_seconds' => 3, 'message' => 'Payment rejected',
                'exception' => ['trace' => 'must-stay-private'],
            ]),
        ]);
        $this->getJson('/spinto/api/runs/'.$id)->assertJsonPath('steps.0.attempts.0.retry.backoff', 3)
            ->assertDontSee('Payment rejected')->assertDontSee('must-stay-private');
        config(['spinto.show_errors' => true, 'spinto.show_payloads' => true]);
        $this->getJson('/spinto/api/runs/'.$id)->assertJsonPath('steps.0.attempts.0.retry.reason', 'Payment rejected')
            ->assertJsonPath('output.notice', 'Payload exceeds the 64 KiB preview limit.')
            ->assertDontSee('must-stay-private');
    }

    public function test_dashboard_defers_scoped_metrics_and_paginates_equal_timestamps_without_gaps(): void
    {
        $this->allow();
        $this->freezeTime();
        $ids = [];
        for ($i = 0; $i < 27; $i++) {
            $ids[] = $this->runRow(['created_at' => now()->subMinute()->setMicrosecond(123456)->format('Y-m-d H:i:s.u')]);
        }
        $this->runRow(['status' => 'failed', 'created_at' => now()->subHours(2)]);
        $this->getJson('/spinto', self::VISIT)->assertJsonPath('deferredProps.default.0', 'overview')
            ->assertJsonMissingPath('props.overview')->assertJsonCount(12, 'props.spinto.navigation');
        $this->getJson('/spinto?range=1h', self::OVERVIEW)->assertJsonMissingPath('props.spinto')
            ->assertJsonPath('props.overview.value.stats.4.value', 0)->assertJsonPath('props.overview.value.stats.5.value', 27);
        $first = $this->getJson('/spinto/runs?range=1h', self::VISIT)->assertJsonCount(25, 'props.rows.value.items')
            ->json('props.rows.value');
        $second = $this->getJson('/spinto/runs?range=1h&cursor='.$first['nextCursor'], self::VISIT)
            ->assertJsonCount(2, 'props.rows.value.items')->assertJsonPath('props.rows.value.nextCursor', null)->json('props.rows.value');
        self::assertEqualsCanonicalizing($ids, array_column([...$first['items'], ...$second['items']], 'id'));
        $this->getJson('/spinto/reports/runs?format=json&rows=3&status=completed')->assertJsonCount(3, 'records.runs.items')
            ->assertJsonPath('records.summary.byStatus.completed', 3);
    }

    public function test_report_requires_both_payload_opt_ins_and_preserves_json_pointers(): void
    {
        $this->allow();
        $id = $this->runRow(['payload_codec' => 'avro', 'arguments' => Avro::serialize([[
            'reference' => 'order-315', 'a/b~c' => ['apiKey' => 'private-value'],
        ]])]);
        $url = '/spinto/reports/run/'.$id.'?format=json';
        $this->getJson($url.'&sections=payloads')->assertJsonPath('payloads', 'hidden')->assertDontSee('order-315');
        config(['spinto.show_payloads' => true]);
        $this->getJson($url)->assertJsonMissingPath('records.input')->assertDontSee('order-315');
        $this->getJson($url.'&sections=payloads')->assertJsonPath('payloads', 'redacted')
            ->assertJsonPath('records.input.value.json.0.reference', 'order-315')
            ->assertJsonPath('records.input.value.redactedPaths.0', '/0/a~1b~0c/apiKey')
            ->assertJsonMissingPath('records.graph')->assertDontSee('private-value');
    }

    public function test_verification_does_not_change_a_successful_outcome(): void
    {
        $this->allow();
        config(['spinto.expectations' => ['Order' => ['status' => 'completed', 'max_duration_ms' => 5000]]]);
        $id = $this->runRow(['closed_at' => now()]);
        $this->getJson('/spinto/verification', self::VISIT)->assertJsonPath('props.workflows.value.0.runs.0.checks.0.outcome', 'pass')
            ->assertJsonPath('props.workflows.value.0.runs.0.checks.1.outcome', 'fail');
        $this->getJson('/spinto/runs/'.$id, self::VISIT)->assertJsonPath('props.detail.facts.behavior.failed', 1)
            ->assertJsonPath('props.detail.run.status', 'completed');
    }

    public function test_retry_card_list_and_inspector_require_an_actual_retry_task(): void
    {
        $this->allow();
        $id = $this->runRow(['status' => 'waiting']);
        $step = (string) Str::ulid();
        DB::table('activity_executions')->insert([
            'id' => $step, 'workflow_run_id' => $id, 'activity_class' => 'CheckStock',
            'activity_type' => 'CheckStock', 'sequence' => 1, 'status' => 'pending', 'created_at' => now()->subMinute(),
        ]);
        $payload = ['activity_execution_id' => $step];
        DB::table('workflow_tasks')->insert([
            'id' => (string) Str::ulid(), 'workflow_run_id' => $id, 'task_type' => 'activity',
            'status' => 'ready', 'available_at' => now()->addMinute(), 'payload' => json_encode($payload),
        ]);
        $this->getJson('/spinto', self::OVERVIEW)->assertJsonPath('props.overview.value.stats.3.value', 0);
        DB::table('workflow_tasks')->update(['payload' => json_encode($payload + ['retry_after_attempt_id' => (string) Str::ulid()])]);
        $this->getJson('/spinto', self::OVERVIEW)->assertJsonPath('props.overview.value.stats.3.value', 1);
        $this->getJson('/spinto/waiting?activity=retryScheduled', self::VISIT)->assertJsonCount(1, 'props.rows.value.items')
            ->assertJsonPath('props.rows.value.items.0.activity', 'retryScheduled');
        $this->getJson('/spinto/runs/'.$id, self::VISIT)->assertJsonPath('props.detail.run.activity', 'retryScheduled')
            ->assertJsonPath('props.detail.entries.0.wakeAt.state', 'value');
    }

    public function test_application_wide_job_metadata_is_opt_in_and_never_exposes_commands_or_stacks(): void
    {
        $this->allow();
        config(['queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']]);
        DB::statement('CREATE TABLE failed_jobs (id INTEGER PRIMARY KEY, uuid TEXT, connection TEXT, queue TEXT,
            payload TEXT, exception TEXT, failed_at DATETIME)');
        DB::table('failed_jobs')->insert([
            'id' => 1, 'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'billing', 'failed_at' => now(),
            'payload' => json_encode(['displayName' => 'SendInvoice', 'data' => ['command' => 'private-command']]),
            'exception' => "Invoice failed
private-trace",
        ]);
        foreach (['failed-jobs', 'failed-jobs/1', 'reports/queues?format=json'] as $route) {
            $this->getJson('/spinto/'.$route, self::VISIT)->assertOk()->assertDontSee('SendInvoice');
        }
        config(['spinto.show_queues' => true, 'spinto.show_payloads' => true, 'spinto.show_errors' => true,
            'queue.connections' => []]);
        $this->getJson('/spinto/failed-jobs/1', self::VISIT)->assertJsonPath('props.job.value.name.value', 'SendInvoice')
            ->assertJsonPath('props.job.value.error.message', 'Invoice failed')->assertDontSee('private-');
        $this->getJson('/spinto/reports/queues?format=json&sections=failedJobs,payloads')
            ->assertOk()->assertSee('SendInvoice')->assertDontSee('private-');
    }
}
