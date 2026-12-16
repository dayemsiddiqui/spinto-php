<?php

declare(strict_types=1);

namespace Spinto;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** Build all three views from the same observed entries. A deadline is never a completion. */
final class Execution
{
    public static function graph(array $run, array $entries): array
    {
        $finished = $run['durationIsFinal'];
        $frontier = $finished ? 'finished' : match ($run['activity']) {
            'running' => 'running', 'queued' => 'queued', default => 'suspended',
        };
        $label = $finished ? ucfirst($run['statusRaw']) : 'Next step unknown';
        $nodes = $edges = [];
        $columns = [[['id' => 'run:start', 'kind' => 'start', 'name' => 'Started']]];
        $until = $group = null;
        foreach ($entries as $entry) {
            $parallel = $group !== null && $group === $entry['parallelGroup'];
            $group = $entry['parallelGroup'];
            if (!$parallel && (!$until || $entry['startedAt'] >= $until)) {
                $columns[] = [];
            }
            $columns[array_key_last($columns)][] = $entry;
            $end = $entry['finishedAt']['value'] ?? ($entry['status'] === 'pending' ? $run['provenance']['readAt'] : $entry['startedAt']);
            $until = max($until, $end);
        }
        $columns[] = [['id' => $finished ? 'run:end' : 'run:frontier', 'kind' => $finished ? 'end' : 'frontier', 'name' => $label]];
        foreach ($columns as $i => $column) {
            foreach ($column as $lane => $entry) {
                $nodes[] = [
                    'id' => $entry['id'], 'entryIndex' => $entry['index'] ?? null, 'kind' => $entry['kind'],
                    'label' => $entry['name'], 'status' => $entry['status'] ?? null, 'column' => $i, 'lane' => $lane,
                ];
                foreach ($columns[$i - 1] ?? [] as $previous) {
                    $edges[] = ['from' => $previous['id'], 'to' => $entry['id'], 'kind' => 'observedSequence'];
                }
            }
        }

        return ['nodes' => $nodes, 'edges' => $edges, 'frontier' => ['kind' => $frontier, 'label' => $label]];
    }

    public static function timeline(array $run, array $entries): array
    {
        $events = [];
        $add = static function ($at, string $kind, string $label, string $field, ?string $entryId = null, ?string $detail = null) use (&$events) {
            if ($at) {
                $at = is_string($at) ? Carbon::parse($at) : $at;
                $events[] = compact('at', 'kind', 'label', 'field', 'entryId', 'detail') + ['source' => 'workflowStore'];
            }
        };
        $table = $run['provenance']['table'];
        $add($run['createdAt'], 'runCreated', 'Run created', $table.'.created_at');
        foreach ($entries as $entry) {
            $id = $entry['id'];
            $source = $entry['provenance']['table'];
            $add($entry['startedAt'], 'entryReached', 'Reached '.$entry['name'], $source, $id);
            foreach ($entry['attempts'] as $attempt) {
                $try = 'Try '.$attempt['number'];
                $add($attempt['startedAt'], 'tryStarted', $try.' started', 'activity_attempts.started_at', $id, $try);
                $outcome = match ($attempt['outcome']) {
                    'succeeded' => 'trySucceeded', 'interrupted' => 'tryInterrupted', default => 'tryFailed',
                };
                $add($attempt['finishedAt']['value'] ?? null, $outcome, $try, 'activity_attempts.closed_at', $id,
                    $try.(isset($attempt['error']['value']) ? ' · '.$attempt['error']['value']['firstLine'] : ''));
                if (isset($attempt['retryAt']['value'])) {
                    $add($attempt['finishedAt']['value'] ?? null, 'retryScheduled', 'Retry scheduled', 'workflow_history_events', $id,
                        'Next try scheduled for '.$attempt['retryAt']['value']);
                }
            }
            if ($entry['status'] === 'pending') {
                $add($entry['wakeAt']['value'] ?? null, 'scheduled', match ($entry['kind']) { 'step' => 'Next try', 'sleep' => 'Wake', default => 'Timeout' }, $source, $id);
            }
            $kind = match ($entry['endedBy']['value'] ?? null) {
                'resumed' => 'waitResumed', 'timedOut' => 'waitTimedOut',
                default => $entry['status'] === 'failed' ? 'entryFailed' : 'entryCompleted',
            };
            $add($entry['finishedAt']['value'] ?? null, $kind, 'Finished '.$entry['name'], $source, $id);
        }
        $kind = match ($run['status']) {
            'failed' => 'runFailed', 'cancelled', 'terminated' => 'runCancelled', default => 'runCompleted',
        };
        $add($run['finishedAt']['value'] ?? null, $kind, 'Run '.$run['status'], $table.'.closed_at');
        usort($events, fn ($a, $b) => $a['at'] <=> $b['at']);
        foreach ($events as $index => &$event) {
            $event['seq'] = $index + 1;
        }

        return $events;
    }

    /** Keep activity timings separate from queue delivery timings, which Laravel does not persist. */
    public static function attempts(array $detail): ?array
    {
        $tries = [];
        foreach ($detail['entries'] as $entry) {
            foreach ($entry['attempts'] as $try) {
                $end = $try['finishedAt']['value'] ?? null;
                $start = $try['startedAt'];
                $tries[] = [
                    'entryId' => $entry['id'], 'name' => $entry['name'], 'attempt' => $try['number'],
                    'outcome' => RunPresenter::known($try['outcome']), 'error' => $try['error'],
                    'startedAt' => RunPresenter::known($start), 'finishedAt' => $try['finishedAt'],
                    'durationMs' => RunPresenter::known($start && $end ? RunPresenter::ms($start, $end) : null),
                ];
            }
        }

        return !$tries ? null : ['runId' => $detail['run']['id'], 'activityTries' => $tries,
            'jobAttempts' => [], 'links' => [], 'gaps' => [], 'provenance' => RunPresenter::source('activity_attempts')];
    }

    public static function facts(array $run, bool $cut, CarbonInterface $start): array
    {
        $reason = 'Showing a partial history. Spinto reads up to 200 entries per record type and 500 history events.';
        $gaps = [];
        if ($cut || $run['purged']) {
            $gaps[] = ['kind' => $cut ? 'readLimit' : 'deleted', 'completeness' => 'partial', 'source' => 'workflowStore',
                'detail' => $cut ? $reason : 'Durable Workflow pruned the details of this run.'];
        }

        return [
            'execution' => ['status' => $run['status'], 'statusRaw' => $run['statusRaw'], 'activity' => $run['activity'], 'source' => 'workflowStore'],
            'evidence' => ['completeness' => $gaps ? 'partial' : 'unknown', 'gaps' => $gaps,
                'bounds' => $cut ? [['id' => 'journal', 'label' => 'Journal', 'reason' => $reason, 'limit' => 200,
                    'returned' => 200, 'completeness' => 'partial', 'total' => RunPresenter::unknown(), 'window' => null, 'nextCursor' => null]] : []],
            'observation' => ['availability' => 'none', 'completeness' => 'unknown', 'freshness' => 'unknown',
                'writtenThrough' => RunPresenter::unknown(), 'knownLost' => RunPresenter::unknown(), 'observers' => [],
                'detail' => 'This dashboard reads the Laravel workflow store. It does not install a queue worker observer.'],
            'reconciliation' => ['outcome' => 'notRun', 'detail' => 'The application runtime was not called separately.'],
            'snapshot' => ['consistency' => 'interval', 'readStartedAt' => $start, 'readFinishedAt' => now(), 'rereads' => 0,
                'detail' => 'The run and its related rows were read in separate database queries.'],
        ];
    }
}
