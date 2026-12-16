<?php

declare(strict_types=1);

namespace Spinto;

use Illuminate\Database\Eloquent\Builder;
use Workflow\Models\StoredWorkflow;
use Workflow\Timer;

/**
 * The original Workflow\WorkflowStub writes one stored workflow per numeric ID.
 * Pick metadata columns explicitly. Results, arguments and exceptions may contain serialized PHP.
 */
final class LegacyRunView
{
    public const COLUMNS = ['id', 'class', 'status', 'created_at', 'updated_at'];
    public const STATUSES = ['running', 'waiting', 'completed', 'failed', 'pending', 'created', 'continued'];

    private const LIMIT = 200;

    public static function query(): Builder
    {
        $model = config('workflows.stored_workflow_model', StoredWorkflow::class);

        return $model::query();
    }

    public static function rows(Builder $query): Builder
    {
        $latest = fn ($relation) => $relation->select('stored_workflow_id', 'class')->reorder('id', 'desc')->limit(1);

        return $query->select(self::COLUMNS)->with(['logs' => $latest, 'exceptions' => $latest])
            ->latest('created_at')->latest('id');
    }

    private static function identity(StoredWorkflow $run): array
    {
        return [
            'id' => (string) $run->getKey(), 'name' => $run->class, 'status' => $run->getRawOriginal('status'),
            'created' => $run->created_at, 'updated' => $run->updated_at, 'started' => null, 'ended' => null,
            'instance' => null, 'queue' => null, 'wait' => null, 'deadline' => null,
        ];
    }

    public static function row(StoredWorkflow $run): array
    {
        $source = $run->exceptions->first()?->class;

        return self::identity($run) + [
            'lastStep' => $run->logs->first()?->class,
            'error' => $source ? 'Exception in '.class_basename($source) : null,
        ];
    }

    public static function detail(StoredWorkflow $run): array
    {
        $limit = self::LIMIT + 1;
        $logs = $run->logs()->limit($limit)->get(['id', 'index', 'class', 'created_at']);
        $timers = $run->timers()->limit($limit)->get(['id', 'index', 'stop_at', 'created_at']);
        $signals = $run->signals()->limit($limit)->get(['id', 'method', 'created_at']);
        $exceptions = $run->exceptions()->limit($limit)->get(['id', 'class', 'created_at']);
        $truncated = false;
        foreach ([$logs, $timers, $signals, $exceptions] as $items) {
            if ($items->count() > self::LIMIT) {
                $items->pop();
                $truncated = true;
            }
        }

        $steps = [];
        $events = [];
        $fired = $logs->where('class', Timer::class)->keyBy('index');
        $scheduled = $timers->keyBy('index');
        foreach ($logs as $log) {
            $timer = $log->class === Timer::class;
            $events[] = ['type' => $timer ? 'Timer fired' : 'Logged '.class_basename($log->class), 'time' => $log->created_at];
            if ($timer && $scheduled->has($log->index)) {
                continue;
            }
            $steps[] = [
                'id' => 'log-'.$log->id, 'name' => $log->class, 'kind' => $timer ? 'timer' : 'log',
                'sequence' => $log->index, 'status' => $timer ? 'fired' : 'recorded',
                'created' => $log->created_at, 'started' => null, 'ended' => $timer ? $log->created_at : null,
            ];
        }
        foreach ($timers as $timer) {
            $wake = $fired->get($timer->index);
            $events[] = ['type' => 'Timer scheduled', 'time' => $timer->created_at];
            $steps[] = [
                'id' => 'timer-'.$timer->id, 'name' => 'Timer', 'kind' => 'timer', 'sequence' => $timer->index,
                'status' => $wake ? 'fired' : ($truncated ? 'unknown' : 'scheduled'),
                'created' => $timer->created_at, 'started' => null, 'ended' => $wake?->created_at,
                'deadline' => $timer->stop_at,
            ];
        }
        foreach ($signals as $signal) {
            $events[] = ['type' => 'Signal received · '.$signal->method, 'time' => $signal->created_at];
            $steps[] = [
                'id' => 'signal-'.$signal->id, 'name' => $signal->method, 'kind' => 'signal',
                'sequence' => null, 'status' => 'received', 'created' => $signal->created_at,
                'started' => null, 'ended' => null,
            ];
        }
        $errors = [];
        foreach ($exceptions as $exception) {
            $source = 'Exception in '.class_basename($exception->class);
            $events[] = ['type' => $source, 'time' => $exception->created_at];
            $errors[] = ['type' => $source, 'message' => $source, 'handled' => null, 'time' => $exception->created_at];
        }

        usort($steps, fn ($a, $b) => $a['created'] <=> $b['created']);
        usort($events, fn ($a, $b) => $a['time'] <=> $b['time']);

        return self::identity($run) + [
            'steps' => $steps, 'errors' => $errors, 'truncated' => $truncated || count($events) > 500,
            'events' => array_slice($events, 0, 500), 'pruned' => false,
            'namespace' => null, 'connection' => null, 'runNumber' => null, 'reason' => null,
            'input' => null, 'output' => null,
        ];
    }
}
