<?php

declare(strict_types=1);

namespace Spinto;

use Workflow\V2\Models\WorkflowRun;

final class RunView
{
    private const LIMIT = 200;
    private const HISTORY_LIMIT = 500;

    private static function identity(WorkflowRun $run): array
    {
        return [
            'id' => $run->id, 'instance' => $run->workflow_instance_id, 'name' => $run->workflow_type,
            'status' => $run->status->value, 'queue' => $run->queue, 'created' => $run->created_at,
            'started' => $run->started_at, 'ended' => $run->closed_at,
            'wait' => Display::text($run->summary?->wait_reason ?? $run->summary?->wait_kind),
            'deadline' => $run->summary?->wait_deadline_at, 'waitKind' => $run->summary?->wait_kind,
            'updated' => $run->last_progress_at ?? $run->updated_at, 'pruned' => (bool) $run->details_pruned_at,
        ];
    }

    private static function error($failure): ?string
    {
        if (!$failure) {
            return null;
        }

        return config('spinto.show_errors') ? Display::text($failure->message) : class_basename($failure->exception_class);
    }

    private static function retry($event): ?array
    {
        if (!$event) {
            return null;
        }

        return [
            'available' => $event->available,
            'backoff' => is_numeric($event->backoff) ? (int) $event->backoff : null,
            'reason' => config('spinto.show_errors') && is_string($event->reason) ? Display::text($event->reason) : null,
        ];
    }

    public static function row(WorkflowRun $run): array
    {
        $step = $run->activityExecutions->first();
        $task = $run->tasks->first();

        $identity = self::identity($run);
        if ($task && $identity['status'] === 'waiting') {
            $identity['waitKind'] = 'activity_retry';
            $identity['deadline'] = $task->available_at;
            if ($step?->id !== $task->activity_id) {
                $step = null;
            }
        }

        return $identity + [
            'lastStep' => $step?->activity_type, 'lastStatus' => $step?->status?->value,
            'lastTime' => $step?->closed_at ?? $step?->created_at, 'lastId' => $step?->id,
            'lastSequence' => $step?->sequence, 'tries' => $step?->attempt_count,
            'error' => self::error($run->failures->first()),
        ];
    }

    public static function detail(WorkflowRun $run): array
    {
        $limit = self::LIMIT + 1;
        $activityQuery = $run->activityExecutions()->getQuery()->select([
            'id', 'sequence', 'activity_type', 'status', 'parallel_group_path', 'created_at',
            'started_at', 'closed_at', 'queue', 'attempt_count', 'payload_codec',
        ]);
        $activities = Display::selectPayloads($activityQuery, 'arguments', 'result')->limit($limit)->get();
        $timers = $run->timers()->limit($limit)->get();
        $waits = $run->waits()->whereNotIn('kind', ['activity', 'timer'])->limit($limit)->get([
            'id', 'kind', 'sequence', 'status', 'summary', 'target_name', 'opened_at', 'resolved_at',
            'deadline_at', 'resume_source_kind',
        ]);
        $attempts = $run->activityAttempts()->limit($limit)->get([
            'id', 'activity_execution_id', 'attempt_number', 'status', 'started_at', 'closed_at',
        ]);
        $retries = $run->historyEvents()->where('event_type', 'ActivityRetryScheduled')->limit($limit)->get([
            'payload->activity_attempt_id as attempt', 'payload->retry_available_at as available',
            'payload->retry_backoff_seconds as backoff', 'payload->message as reason',
        ]);
        $failures = $run->failures()->limit($limit)->get([
            'source_id', 'exception_class', 'handled', 'message', 'created_at',
        ]);
        $history = $run->historyEvents()->limit(self::HISTORY_LIMIT + 1)
            ->get(['sequence', 'event_type', 'recorded_at', 'recorded_at_utc']);

        $truncated = $history->count() > self::HISTORY_LIMIT;
        foreach ([$activities, $timers, $waits, $attempts, $failures, $retries] as $items) {
            if ($items->count() > self::LIMIT) {
                $items->pop();
                $truncated = true;
            }
        }

        $pending = $run->status->value === 'waiting' ? Dashboard::retryTasks($run->tasks())->limit($limit)->get()->keyBy('activity_id') : collect();
        $byActivity = $attempts->groupBy('activity_execution_id');
        $byAttempt = $retries->keyBy('attempt');
        $steps = [];
        foreach ($activities as $step) {
            $steps[] = [
                'id' => $step->id, 'name' => $step->activity_type, 'kind' => 'activity',
                'sequence' => $step->sequence, 'status' => $step->status->value,
                'group' => data_get($step->parallel_group_path, '0.parallel_group_id'),
                'created' => $step->created_at, 'started' => $step->started_at, 'ended' => $step->closed_at,
                'deadline' => $pending->get($step->id)?->available_at,
                'queue' => $step->queue, 'attemptCount' => $step->attempt_count,
                'attempts' => $byActivity->get($step->id, collect())->map(fn ($a) => [
                    'number' => $a->attempt_number, 'status' => $a->status->value,
                    'started' => $a->started_at, 'ended' => $a->closed_at,
                    'retry' => self::retry($byAttempt->get($a->id)),
                ])->values(),
                'input' => Display::payload($step->arguments, $step->payload_codec),
                'output' => Display::payload($step->result, $step->payload_codec),
                'error' => self::error($failures->firstWhere('source_id', $step->id)),
            ];
        }
        foreach ($timers as $timer) {
            $steps[] = [
                'id' => $timer->id, 'name' => 'Sleep for '.$timer->delay_seconds.'s', 'kind' => 'timer',
                'sequence' => $timer->sequence,
                'status' => match ($timer->status->value) {
                    'pending' => 'scheduled', 'fired' => 'fired', default => 'cancelled',
                },
                'created' => $timer->created_at, 'started' => $timer->created_at,
                'deadline' => $timer->fire_at, 'ended' => $timer->fired_at,
            ];
        }
        foreach ($waits as $wait) {
            $steps[] = [
                'id' => $wait->id, 'name' => Display::text($wait->target_name ?: $wait->summary ?: $wait->kind),
                'kind' => $wait->kind, 'sequence' => $wait->sequence,
                'status' => $wait->status === 'open' ? 'waiting' : $wait->status,
                'created' => $wait->opened_at, 'started' => $wait->opened_at,
                'deadline' => $wait->deadline_at, 'ended' => $wait->resolved_at,
                'reason' => Display::text($wait->summary), 'source' => $wait->resume_source_kind,
            ];
        }
        usort($steps, static fn ($a, $b) => ($a['created'] <=> $b['created']) ?: ($a['sequence'] <=> $b['sequence']));

        $identity = self::identity($run);
        if ($pending->isNotEmpty()) {
            $identity['waitKind'] = 'activity_retry';
            $identity['deadline'] = $pending->first()->available_at;
        }

        return $identity + [
            'namespace' => $run->namespace ?: 'default', 'connection' => $run->connection,
            'runNumber' => $run->run_number,
            'truncated' => $truncated, 'steps' => $steps, 'reason' => Display::text($run->closed_reason),
            'input' => Display::payload($run->arguments, $run->payload_codec),
            'output' => Display::payload($run->output, $run->output_payload_codec ?? $run->payload_codec),
            'errors' => $failures->map(fn ($f) => [
                'type' => class_basename($f->exception_class), 'message' => self::error($f),
                'handled' => $f->handled, 'time' => $f->created_at,
            ]),
            'events' => $history->take(self::HISTORY_LIMIT)->map(fn ($event) => [
                'sequence' => $event->sequence, 'type' => $event->getRawOriginal('event_type'), 'time' => $event->recorded_at,
            ]),
        ];
    }
}
