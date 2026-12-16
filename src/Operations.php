<?php

declare(strict_types=1);

namespace Spinto;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class Operations
{
    public function __construct(private Request $request, private Dashboard $store)
    {
    }

    public function page(string $screen, int $limit = 25, bool $report = false): array
    {
        return match ($screen) {
            'verification' => Verification::page($this->store),
            'environment' => ['capabilities' => Panel::read(fn () => $this->capabilities())],
            'workers' => Observations::workers($this->store),
            'traces' => Observations::attempts($this->store, $this->request),
            'queues' => ['table' => $this->queueTable(), 'rows' => $this->depths()],
            'failed-jobs' => $this->failures($limit, $report),
            'batches' => $this->batches($limit, $report),
        } + ['pollSeconds' => Panel::poll()];
    }

    private function queueTable(): array
    {
        $table = WorkflowPages::table('queues', [
            'queue' => ['Queue'], 'pending' => ['Pending', 'count'], 'delayed' => ['Delayed', 'count', 'sm'],
            'reserved' => ['Reserved', 'count', 'sm'], 'oldestPendingAgeMs' => ['Oldest pending', 'duration', 'md'],
            'accuracy' => ['Counts', 'text', 'sm'],
        ], 'connection', '', 'Queue monitoring is off');
        $table['emptyState']['body'] = 'Set SPINTO_SHOW_QUEUES=true to let dashboard viewers see application-wide queue data.';

        return $table;
    }

    /** Laravel queues are application-wide and have no workflow namespace. */
    private function connections(): array
    {
        if (!config('spinto.show_queues')) {
            return [];
        }

        $connections = [];
        foreach (config('queue.connections', []) as $name => $options) {
            $driver = $options['driver'] ?? 'unknown';
            $connections[] = [
                'connection' => $name, 'driver' => $driver,
                'accuracy' => in_array($driver, ['database', 'redis'], true)
                    ? RunPresenter::known('exact') : RunPresenter::unknown('Only database and Redis counts are supported.'),
            ];
        }

        return $connections;
    }

    private function depths(): array
    {
        $rows = [];
        foreach ($this->connections() as $row) {
            $name = $row['connection'];
            $queue = config("queue.connections.$name.queue") ?: 'default';
            $row += ['queue' => $queue, 'isDefault' => $name === config('queue.default')];
            $missing = $row['accuracy'];
            if ($missing['state'] === 'value') {
                try {
                    $driver = Queue::connection($name);
                    $oldest = $driver->creationTimeOfOldestPendingJob($queue);
                    $at = is_numeric($oldest) ? Carbon::createFromTimestamp($oldest) : null;
                    $row += [
                        'pending' => RunPresenter::known($driver->pendingSize($queue)),
                        'delayed' => RunPresenter::known($driver->delayedSize($queue)),
                        'reserved' => RunPresenter::known($driver->reservedSize($queue)),
                        'oldestPendingAt' => RunPresenter::known($at),
                        'oldestPendingAgeMs' => RunPresenter::known($at ? RunPresenter::ms($at, now()) : null),
                    ];
                } catch (Throwable $e) {
                    report($e);
                    $missing = $row['accuracy'] = RunPresenter::unknown('The queue driver could not return counts.');
                }
            }
            $rows[] = $row + array_fill_keys(['pending', 'delayed', 'reserved', 'oldestPendingAt', 'oldestPendingAgeMs'], $missing)
                + ['provenance' => $this->origin($name, config("queue.connections.$name.table"), $queue)];
        }

        return $rows;
    }

    private function origin(?string $connection, ?string $table, string $key): array
    {
        return compact('connection', 'table', 'key') + ['source' => 'queueStore', 'store' => 'Laravel', 'readAt' => now()];
    }

    private function source(string $type): array
    {
        if (!config('spinto.show_queues')) {
            return RunPresenter::unknown('Application-wide queue data is hidden. Enable SPINTO_SHOW_QUEUES to show it.');
        }
        $config = config("queue.$type", []);
        if ($type === 'failed' && !in_array($config['driver'] ?? null, ['database', 'database-uuids'], true)) {
            return RunPresenter::unknown('The application does not use the database failed job provider.');
        }
        $connection = $config['database'] ?? null;
        $table = $config['table'] ?? null;
        if (!$table || !DB::connection($connection)->getSchemaBuilder()->hasTable($table)) {
            return RunPresenter::unknown('The queue table is not installed on this connection.');
        }

        return RunPresenter::known(['connection' => $connection, 'tables' => [$table],
            'schema' => ['outcome' => 'pass', 'detail' => 'The configured table exists.', 'missing' => []]]);
    }

    private function query(string $type): Builder
    {
        $source = $this->source($type);
        if ($source['state'] !== 'value') {
            abort(503, $source['reason']);
        }

        return DB::connection($source['value']['connection'])->table($source['value']['tables'][0]);
    }

    public static function paginate(Builder $query, int $limit, ?string $cursor, array $columns, callable $present): array
    {
        $total = (clone $query)->count();
        foreach ($columns as $column) {
            $query->orderByDesc($column);
        }
        $page = $query->cursorPaginate($limit, ['*'], 'cursor', WorkflowPages::cursor($cursor, $columns) ?? '');

        return ['items' => $page->getCollection()->map($present)->values()->all(), 'perPage' => $limit,
            'nextCursor' => $page->nextCursor()?->encode(), 'total' => RunPresenter::known($total)];
    }

    private function failures(int $limit, bool $report): array
    {
        $filters = ['connection' => $this->parameter('connection'), 'queue' => $this->parameter('queue'),
            'cursor' => $report ? null : $this->parameter('cursor'), 'perPage' => $limit];
        $controls = [];
        $jobs = Panel::read(function () use ($filters, $limit, $report, &$controls) {
            $source = $this->source('failed');
            $page = $source;
            if ($source['state'] === 'value') {
                $query = $this->query('failed');
                foreach (['connection', 'queue'] as $key) {
                    $options = (clone $query)->distinct()->orderBy($key)->limit(100)->pluck($key)
                        ->map(fn ($name) => ['value' => $name, 'label' => $name, 'count' => null])->all();
                    $controls[] = compact('key', 'options') + ['kind' => 'select', 'value' => $filters[$key], 'label' => ucfirst($key)];
                    if ($filters[$key] !== null) {
                        $query->where($key, $filters[$key]);
                    }
                }
                $page = RunPresenter::known(self::paginate($this->projectJob($query), $limit, $filters['cursor'], ['failed_at', 'id'],
                    fn ($row) => $this->job($row, $report)));
            }

            return compact('filters', 'page') + ['cloud' => RunPresenter::known(null), 'actions' => []];
        });
        $table = WorkflowPages::table('failedJobs', [
            'name' => ['Job'], 'error' => ['Error', 'error'], 'queue' => ['Queue', 'text', 'md'],
            'failedAt' => ['Failed', 'timestamp', 'sm'], 'jobId' => ['Job ID', 'identifier', 'lg'],
        ], 'id', Panel::base().'/failed-jobs/{key}', 'No failed jobs', $controls);

        return compact('table', 'jobs');
    }

    private function parameter(string $name): ?string
    {
        $value = $this->request->query($name);

        return is_string($value) && $value !== '' ? mb_substr($value, 0, 255) : null;
    }

    private function projectJob(Builder $query): Builder
    {
        $fields = ['id', 'connection', 'queue', 'failed_at'];
        if (config('queue.failed.driver') === 'database-uuids') {
            $fields[] = 'uuid';
        }
        $query->select($fields);
        if (config('spinto.show_errors')) {
            $query->selectRaw('SUBSTRING(exception, 1, 2048) AS error_text');
        }
        // Only JSON envelope metadata. Never deserialize a queued PHP command.
        $length = $query->getConnection()->getDriverName() === 'sqlsrv' ? 'LEN' : 'LENGTH';

        return $query->selectRaw("CASE WHEN $length(payload) <= 65536 THEN payload END AS envelope");
    }

    private function job(object $row, bool $report): array
    {
        $envelope = json_decode($row->envelope ?? '', true, 16);
        $name = $envelope['displayName'] ?? null;
        $id = (string) ($row->uuid ?? $row->id);
        $message = Display::text(isset($row->error_text) ? (strtok($row->error_text, "\r\n") ?: null) : null) ?: 'Error details are hidden.';
        $payload = ['state' => 'redacted', 'reason' => 'Queued PHP commands and context stay private.'];
        if (!$this->store->legacy && config('spinto.show_payloads') && (!$report || Reports::requested('payloads')) && is_array($envelope)) {
            $metadata = array_intersect_key($envelope, array_flip(['displayName', 'uuid', 'maxTries', 'maxExceptions', 'timeout', 'retryUntil', 'createdAt']));
            $payload = RunPresenter::payload(['value' => Display::values($metadata)]);
        }

        return [
            'id' => (int) $row->id, 'jobId' => $id, 'name' => RunPresenter::known(is_string($name) ? Display::text($name) : null),
            'connection' => $row->connection, 'queue' => $row->queue, 'failedAt' => Carbon::parse($row->failed_at),
            'error' => ['firstLine' => strtok($message, "\r\n") ?: $message, 'message' => $message],
            'payload' => $payload, 'contextKeys' => RunPresenter::unknown(), 'batchId' => RunPresenter::unknown(),
            'actions' => !$report && !config('spinto.demo') && preg_match('/^[a-zA-Z0-9-]+$/D', $id) ? [self::action('retry', 'Retry job', "queue:retry $id")] : [],
            'provenance' => $this->origin(config('queue.failed.database'), config('queue.failed.table'), $id),
        ];
    }

    public function failedJob(string $id): array
    {
        $job = Panel::read(function () use ($id) {
            $row = $this->projectJob($this->query('failed'))->find($id);

            return $row ? $this->job($row, false) : null;
        });

        return compact('id', 'job');
    }

    public static function action(string $key, string $label, string $command): array
    {
        return compact('key', 'label') + ['enabled' => false, 'disabledReason' => 'Spinto is read-only.', 'cliEquivalent' => 'php artisan '.$command];
    }

    private function batches(int $limit, bool $report): array
    {
        $filters = ['cursor' => $report ? null : $this->parameter('cursor'), 'perPage' => $limit];
        $table = WorkflowPages::table('batches', [
            'name' => ['Batch'], 'state' => ['State', 'status'], 'progress' => ['Jobs', 'text', 'sm'],
            'createdAt' => ['Created', 'timestamp', 'md'], 'finishedAt' => ['Finished', 'timestamp', 'lg'],
        ], 'id', Panel::base().'/batches/{key}', 'No batches yet');
        $rows = Panel::read(fn () => self::paginate($this->batchQuery(), $limit, $filters['cursor'], ['created_at', 'id'], $this->summary(...)));

        return compact('filters', 'table', 'rows');
    }

    private function batchQuery(): Builder
    {
        return $this->query('batching')->select(['id', 'name', 'total_jobs', 'pending_jobs', 'failed_jobs', 'created_at', 'cancelled_at', 'finished_at']);
    }

    private function summary(object $row): array
    {
        return [
            'id' => $row->id, 'name' => RunPresenter::known(Display::text($row->name)),
            'state' => $row->cancelled_at ? 'cancelled' : ($row->finished_at ? 'finished' : 'inProgress'),
            'totalJobs' => $row->total_jobs, 'pendingJobs' => $row->pending_jobs, 'failedJobs' => $row->failed_jobs,
            'processedJobs' => $row->total_jobs - $row->pending_jobs, 'allowFailures' => RunPresenter::unknown('Serialized batch options stay private.'),
            'createdAt' => Carbon::createFromTimestamp($row->created_at),
            'cancelledAt' => RunPresenter::known($row->cancelled_at ? Carbon::createFromTimestamp($row->cancelled_at) : null),
            'finishedAt' => RunPresenter::known($row->finished_at ? Carbon::createFromTimestamp($row->finished_at) : null),
            'provenance' => $this->origin(config('queue.batching.database'), config('queue.batching.table'), $row->id),
        ];
    }

    public function batch(string $id): array
    {
        $detail = Panel::read(function () use ($id) {
            $row = $this->batchQuery()->addSelect('failed_job_ids')->find($id);
            if (!$row) {
                return null;
            }
            $members = [];
            foreach (array_slice((array) json_decode($row->failed_job_ids ?? '[]', true), 0, 200) as $jobId) {
                if (is_string($jobId)) {
                    $members[] = ['jobId' => $jobId, 'status' => 'failed', 'statusRaw' => 'failed'];
                }
            }

            return ['batch' => $this->summary($row), 'members' => $members, 'membersByStatus' => ['failed' => $row->failed_jobs],
                'actions' => $row->failed_jobs && !config('spinto.demo') && preg_match('/^[a-zA-Z0-9-]+$/D', $id) ? [self::action('retry', 'Retry failed jobs', "queue:retry-batch $id")] : [],
                'evidence' => []];
        });

        return compact('id', 'detail') + ['pollSeconds' => Panel::poll()];
    }

    private function capabilities(): array
    {
        $model = $this->store->query()->getModel();
        $connection = $model->getConnection();
        $legacy = $this->store->legacy;
        $relations = $legacy ? ['logs', 'signals', 'timers', 'exceptions'] : ['summary', 'activityExecutions', 'activityAttempts', 'historyEvents', 'waits', 'timers', 'failures'];
        $tables = ['runs' => $model->getTable()];
        foreach ($relations as $relation) {
            $tables[$relation] = $model->$relation()->getRelated()->getTable();
        }
        $schema = $connection->getSchemaBuilder();
        $missing = array_values(array_filter($tables, fn ($table) => !$schema->hasTable($table)));
        $cloud = RunPresenter::known(null);

        return [
            'contractVersion' => 'spinto.v1', 'store' => ['name' => 'Durable Workflow '.config('spinto.runtime'), 'driver' => $connection->getDriverName(),
                'connection' => $connection->getName(), 'tables' => $tables],
            'listing' => RunPresenter::known(!$missing), 'stepOutputs' => RunPresenter::known(!$legacy && config('spinto.show_payloads')),
            'attemptHistory' => $legacy ? 'legacy' : 'activityAttempts', 'runtimeEvents' => [], 'readOnly' => true,
            'schema' => ['outcome' => $missing ? 'fail' : 'pass', 'missing' => $missing,
                'detail' => $missing ? 'Required tables are missing.' : 'All required workflow tables are present.'],
            'payloads' => !$legacy && config('spinto.show_payloads') ? 'redacted' : 'hidden',
            'queues' => ['sizes' => $this->connections(), 'failedJobs' => $this->source('failed'), 'batches' => $this->source('batching'),
                'cloudFailedJobs' => $cloud, 'platform' => ['kind' => config('app.cloud') ? 'laravelCloud' : 'selfHosted', 'signals' => [], 'cloud' => $cloud],
                'jobHistory' => RunPresenter::unknown('Laravel does not keep a full history of queue deliveries.'),
                'tracing' => RunPresenter::unknown('Activity attempts do not include OpenTelemetry spans.')],
        ];
    }
}
