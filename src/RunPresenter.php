<?php

declare(strict_types=1);

namespace Spinto;

use Carbon\CarbonInterface;

/** Adapt Durable Workflow records to the MIT-licensed Spinto frontend's spinto.v1 contract. */
final class RunPresenter
{
    private const NONE = ['state' => 'none'];
    private const PENDING = ['state' => 'notYet'];

    public static function known(mixed $value): array
    {
        return $value === null ? self::NONE : ['state' => 'value', 'value' => $value];
    }

    public static function unknown(string $reason = 'The workflow store does not record this value.'): array
    {
        return ['state' => 'unavailable', 'reason' => $reason];
    }

    public static function source(string $table, ?string $key = null): array
    {
        return [
            'source' => 'workflowStore', 'store' => 'database', 'connection' => config('workflows.storage.connection'),
            'table' => $table, 'key' => $key, 'readAt' => now(),
        ];
    }

    private static function error(?string $text): array
    {
        return $text ? self::known(['firstLine' => strtok($text, "\r\n") ?: $text, 'message' => $text]) : self::NONE;
    }

    public static function payload(?array $payload, bool $pending = false): array
    {
        if (isset($payload['notice'])) {
            return ['state' => 'redacted', 'reason' => $payload['notice']];
        }
        if (!$payload) {
            return $pending ? self::PENDING : self::NONE;
        }
        $json = $payload['value'];
        $paths = [];
        $walk = static function ($value, string $path) use (&$walk, &$paths) {
            if ($value === '[redacted]') {
                $paths[] = $path;
            } elseif (is_array($value)) {
                foreach ($value as $key => $child) {
                    $walk($child, $path.'/'.strtr((string) $key, ['~' => '~0', '/' => '~1']));
                }
            }
        };
        $walk($json, '');

        return self::known(['json' => $json, 'redactedPaths' => $paths, 'truncated' => false, 'bytes' => strlen(json_encode($json))]);
    }

    public static function ms(CarbonInterface $start, CarbonInterface $end): int
    {
        return max(0, (int) $start->diffInMilliseconds($end, false));
    }

    public static function activity(string $status, ?string $kind): string
    {
        return match ($status) {
            'pending', 'created' => 'queued',
            'running' => 'running',
            'waiting' => match ($kind) {
                'timer', 'sleep' => 'sleeping',
                'retry', 'activity_retry', 'retry_backoff' => 'retryScheduled',
                'signal', 'condition', 'update', 'external' => 'awaitingResume',
                default => 'unknown',
            },
            default => 'finished',
        };
    }

    public static function summary(array $row, ?array $last = null): array
    {
        $legacy = config('spinto.runtime') === 'v1';
        $status = $row['status'];
        $activity = self::activity($status, $row['waitKind'] ?? null);
        $finished = $activity === 'finished';
        $created = $row['created'] ?? $row['started'];
        $end = $row['ended'];
        $tries = $last['tries'] ?? $row['tries'] ?? null;
        if (!$last && ($row['lastStep'] ?? null)) {
            $last = [
                'id' => $row['lastId'] ?? '', 'index' => $row['lastSequence'] ?? 0, 'kind' => 'step',
                'name' => $row['lastStep'], 'status' => $row['lastStatus'] ?? 'unrecognized',
            ];
        }
        if (!$finished && $row['wait'] && ($last['status'] ?? null) !== 'pending') {
            $last = ['id' => '', 'index' => 0, 'kind' => $activity === 'sleeping' ? 'sleep' : 'wait',
                'name' => $row['wait'], 'status' => 'pending'];
            $tries = null;
        }
        $current = $last ? array_intersect_key($last, array_flip(['id', 'index', 'name', 'kind', 'status'])) : null;
        $error = $status === 'failed' ? ($row['error'] ?? $row['errors'][0]['message'] ?? null) : null;
        $attributes = $legacy ? [] : array_filter([
            'instance' => $row['instance'], 'namespace' => $row['namespace'] ?? null, 'run' => isset($row['runNumber']) ? (string) $row['runNumber'] : null,
        ]);

        return [
            'id' => $row['id'], 'workflow' => $row['name'], 'status' => $status, 'statusRaw' => $status,
            'activity' => $activity, 'queue' => $row['queue'] ?: '—', 'createdAt' => $created,
            'finishedAt' => !$finished ? self::PENDING : ($end ? self::known($end) : self::unknown('No finish time was recorded.')),
            'wakeAt' => self::known($finished ? null : $row['deadline']),
            'lastActivityAt' => $end ?? $row['updated'] ?? $row['lastTime'] ?? $created,
            'durationMs' => $created && ($end || !$finished) ? self::ms($created, $end ?? now()) : null,
            'durationIsFinal' => $finished, 'currentEntry' => self::known($current), 'tries' => self::known($tries),
            'failure' => self::error($error), 'attributes' => (object) $attributes,
            'waitingFor' => !$finished && $row['wait'] ? [preg_replace('/^Waiting for (signal |condition |update )?/i', '', $row['wait'])] : [], 'purged' => $row['pruned'] ?? false,
            'provenance' => (config('spinto.demo') && !str_starts_with($row['name'], 'Spinto\\Demo\\') ? ['source' => 'fixture'] : [])
                + self::source($legacy ? 'workflows' : 'workflow_runs', $row['id']),
        ];
    }

    private static function entry(array $step, int $index, bool $finished): array
    {
        $legacy = config('spinto.runtime') === 'v1';
        $kind = match ($step['kind']) {
            'timer' => 'sleep', 'activity', 'log' => 'step', 'signal' => $legacy ? 'inbox' : 'wait', default => 'wait',
        };
        $status = match ($step['status']) {
            'completed', 'resolved', 'fired', 'timed_out', 'received' => 'completed',
            'failed' => 'failed', 'cancelled', 'abandoned' => 'abandoned',
            'recorded', 'unknown' => 'unrecognized', default => $finished ? 'abandoned' : 'pending',
        };
        $start = $step['attempts'][0]['started'] ?? $step['started'] ?? $step['created'];
        $end = $step['ended'];
        $pending = $status === 'pending';
        $wait = in_array($kind, ['wait', 'inbox']);
        $timeout = $step['status'] === 'timed_out' || in_array($step['source'] ?? '', ['timer', 'timeout', 'deadline']);
        $attempts = [];
        foreach ($step['attempts'] ?? [] as $try) {
            // A running attempt has no outcome. The entry itself displays that it is pending.
            if ($try['status'] === 'running') {
                continue;
            }
            $outcome = match ($try['status']) {
                'completed' => 'succeeded', 'failed' => $try['retry'] ? 'failedWillRetry' : 'failedFinal',
                default => 'interrupted',
            };
            $attempts[] = [
                'number' => $try['number'], 'outcome' => $outcome, 'source' => 'workflowStore',
                'startedAt' => $try['started'], 'finishedAt' => self::known($try['ended']),
                'error' => self::error($try['retry']['reason'] ?? ($outcome === 'failedFinal' ? ($step['error'] ?? null) : null)),
                'retryAt' => self::known($try['retry']['available'] ?? null),
            ];
        }
        $table = match ($kind) {
            'step' => $legacy ? 'workflow_logs' : 'activity_executions',
            'sleep' => $legacy ? 'workflow_timers' : 'workflow_run_timers',
            default => $legacy ? 'workflow_signals' : 'workflow_run_waits',
        };

        return [
            'id' => $step['id'], 'index' => $index, 'kind' => $kind, 'kindRaw' => $step['kind'],
            'name' => $step['name'], 'parallelGroup' => $step['group'] ?? null, 'status' => $status, 'statusRaw' => $step['status'],
            'tries' => $step['attemptCount'] ?? 0, 'startedAt' => $start,
            'finishedAt' => $pending ? self::PENDING : self::known($end),
            'wakeAt' => self::known($status === 'abandoned' ? null : ($step['deadline'] ?? null)),
            'endedBy' => !$wait || $legacy ? self::NONE : ($pending ? self::PENDING : self::known($end && $status === 'completed' ? ($timeout ? 'timedOut' : 'resumed') : null)),
            'output' => $legacy ? self::unknown('Serialized legacy values stay private.') : self::payload($step['output'] ?? null, $pending),
            'error' => self::error($step['error'] ?? ($pending && $kind === 'step' && isset($step['deadline'])
                ? (end($attempts)['error']['value']['message'] ?? 'Activity failed. A retry is scheduled.') : null)),
            'durationMs' => $start && $end && !$legacy ? self::known(self::ms($start, $end)) : ($pending ? self::PENDING : self::unknown()),
            'attempts' => $attempts, 'provenance' => self::source($table, $step['id']),
        ];
    }

    public static function detail(array $row, CarbonInterface $start): array
    {
        $finished = self::activity($row['status'], null) === 'finished';
        $entries = $waits = [];
        foreach ($row['steps'] as $step) {
            if (!$step['created'] && !$step['started']) {
                $row['truncated'] = true;
                continue;
            }
            $entry = self::entry($step, count($entries), $finished);
            $entries[] = $entry;
            if ($entry['kind'] === 'wait') {
                $waits[] = [
                    'token' => $entry['name'], 'kind' => 'wait', 'entryId' => self::known($entry['id']),
                    'state' => $entry['endedBy']['value'] ?? ($entry['status'] === 'pending' ? 'waiting' : 'abandoned'),
                    'since' => self::known($entry['startedAt']), 'timeoutAt' => $entry['wakeAt'],
                    'resumedAt' => ($entry['endedBy']['value'] ?? '') === 'resumed' ? $entry['finishedAt'] : self::NONE,
                    'provenance' => $entry['provenance'],
                ];
            }
        }
        $last = collect($entries)->last(fn ($entry) => $entry['status'] === ($finished && $row['status'] === 'failed' ? 'failed' : 'pending'));
        if (($row['waitKind'] ?? null) === 'activity_retry') {
            $last = collect($entries)->first(fn ($entry) => $entry['kind'] === 'step' && $entry['wakeAt']['state'] === 'value') ?? $last;
        }
        $run = self::summary($row, $last ?: (end($entries) ?: null));
        $legacy = config('spinto.runtime') === 'v1';

        $checks = Verification::checks($run);
        $facts = Execution::facts($run, $row['truncated'], $start);
        $facts['behavior'] = Verification::fact($checks);

        return [
            'run' => $run, 'entries' => $entries, 'waits' => $waits, 'error' => $run['failure'],
            'input' => $legacy ? self::unknown('Serialized legacy values stay private.') : self::payload($row['input']),
            'output' => $legacy ? self::unknown('Serialized legacy values stay private.') : self::payload($row['output'], !$finished),
            'contextKeys' => self::unknown('Application context is private.'),
            'timeline' => Execution::timeline($run, $entries), 'graph' => Execution::graph($run, $entries),
            'facts' => $facts, 'evidence' => $checks,
        ];
    }
}
