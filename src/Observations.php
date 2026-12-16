<?php

declare(strict_types=1);

namespace Spinto;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Workflow\V2\Models\WorkerCompatibilityHeartbeat;
use Workflow\V2\Support\NamespaceScope;

/** These are records the runtime already writes. No additional worker process or recording middleware. */
final class Observations
{
    public static function workers(Dashboard $store): array
    {
        $table = WorkflowPages::table('workers', [
            'host' => ['Process'], 'liveness' => ['Status', 'status'], 'lastSeenAt' => ['Last check-in', 'timestamp'],
            'queues' => ['Queues', 'text', 'sm'], 'connection' => ['Connection', 'text', 'md'], 'startedAt' => ['First seen', 'timestamp', 'lg'],
        ], 'id', '', 'No worker heartbeats yet');
        $workers = Panel::read(function () use ($store) {
            if ($store->legacy || !class_exists(WorkerCompatibilityHeartbeat::class)) {
                abort(503, 'This version of Durable Workflow does not record worker compatibility heartbeats.');
            }
            $store->query(); // Enforce the same runtime/version check as runs.
            $query = WorkerCompatibilityHeartbeat::query();
            NamespaceScope::configured()->apply($query);
            $rows = $query->latest('recorded_at')->limit(201)->get([
                'id', 'host', 'process_id', 'connection', 'queue', 'recorded_at', 'expires_at', 'created_at',
            ]);
            $workers = $rows->take(200)->map(fn ($row) => [
                'id' => $row->id, 'host' => $row->host ?: 'Unknown host', 'pid' => $row->process_id ?: '—',
                'connection' => $row->connection ?: config('queue.default'), 'queues' => explode(',', $row->queue ?: 'default'),
                'startedAt' => $row->created_at, 'lastSeenAt' => $row->recorded_at,
                'liveness' => $row->expires_at->isFuture() ? 'seen' : 'notSeen',
                'notSeenAfter' => $row->expires_at, 'source' => 'workflowStore',
            ])->values();

            return ['workers' => $workers, 'checkInSeconds' => 0,
                'bounds' => $rows->count() > 200 ? [WorkflowPages::bound('workers', 'Workers', 200)] : [],
                'provenance' => RunPresenter::source($query->getModel()->getTable())];
        });

        return compact('table', 'workers') + ['actions' => [Operations::action('restart', 'Restart workers', 'queue:restart')],
            'cloud' => RunPresenter::known(null)];
    }

    public static function attempts(Dashboard $store, Request $request): array
    {
        $table = WorkflowPages::table('attempts', [
            'name' => ['Activity'], 'outcome' => ['Outcome', 'status'], 'trace' => ['Trace', 'text', 'sm'],
            'finishedAt' => ['Finished', 'timestamp', 'sm'], 'durationMs' => ['Duration', 'duration', 'md'], 'queue' => ['Queue', 'text', 'lg'],
        ], 'runId', Panel::base().'/runs/{key}', 'No recorded attempts');
        $rows = Panel::read(function () use ($store, $request) {
            if ($store->legacy) {
                abort(503, 'The legacy store has no activity attempt history.');
            }
            $runs = $store->query();
            $model = $runs->getModel();
            $attempts = $model->activityAttempts()->getRelated()->getTable();
            $activities = $model->activityExecutions()->getRelated()->getTable();
            $connection = $model->getConnection();
            $history = $connection->table($attempts.' as t')
                ->join($activities.' as a', fn ($join) => $join->on('t.activity_execution_id', '=', 'a.id')
                    ->on('t.workflow_run_id', '=', 'a.workflow_run_id'))
                ->whereIn('t.workflow_run_id', $runs->select('id'))
                ->select(['t.id', 't.workflow_run_id', 't.activity_execution_id', 't.attempt_number', 't.status',
                    't.started_at', 't.closed_at', 'a.queue', 'a.activity_type']);
            $cursor = $request->query('cursor');

            return Operations::paginate($connection->query()->fromSub($history, 'attempts'), 25, is_string($cursor) ? $cursor : null,
                ['started_at', 'id'], function ($row) {
                    $end = $row->closed_at ? Carbon::parse($row->closed_at) : null;

                    return [
                        'runId' => $row->workflow_run_id, 'entryId' => $row->activity_execution_id, 'id' => $row->id,
                        'name' => RunPresenter::known($row->activity_type), 'attempt' => (int) $row->attempt_number,
                        'queue' => RunPresenter::known($row->queue), 'outcome' => RunPresenter::known($row->status),
                        'finishedAt' => $end ? RunPresenter::known($end) : ['state' => 'notYet'],
                        'durationMs' => $end ? RunPresenter::known(RunPresenter::ms(Carbon::parse($row->started_at), $end)) : ['state' => 'notYet'],
                        'trace' => RunPresenter::known(null), 'source' => 'workflowStore',
                    ];
                });
        });

        return compact('table', 'rows') + ['tracing' => ['exporter' => RunPresenter::unknown('No trace spans in the workflow store.'),
            'viewer' => RunPresenter::known(null)]];
    }
}
