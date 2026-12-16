<?php

declare(strict_types=1);

namespace Spinto;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;

final class WorkflowPages
{
    private const RANGES = ['1h' => 'Last hour', '24h' => 'Last 24 hours', '7d' => 'Last 7 days', '30d' => 'Last 30 days'];
    private const WAITS = [
        'awaitingResume' => ['signal', 'condition', 'update', 'external'],
        'sleeping' => ['timer', 'sleep'],
        'retryScheduled' => [],
    ];
    private const STATUSES = ['pending', 'running', 'waiting', 'completed', 'failed', 'cancelled', 'terminated'];

    public function __construct(private Dashboard $store, private Request $request)
    {
    }

    public static function table(string $resource, array $fields, string $key, string $url, string $empty, array $filters = []): array
    {
        $columns = [];
        foreach ($fields as $field => $spec) {
            $columns[] = ['key' => $field, 'label' => $spec[0], 'kind' => $spec[1] ?? 'text', 'hiddenBelow' => $spec[2] ?? null];
        }

        return compact('resource', 'columns', 'filters') + [
            'recordKey' => $key, 'recordUrl' => $url,
            'emptyState' => ['heading' => $empty, 'body' => 'Records appear here once the application records them.'],
        ];
    }

    private function runTable(string $screen, array $filters = [], bool $compact = false): array
    {
        $fields = ['id' => ['Run', 'identifier'], 'workflow' => ['Workflow']];
        $started = ['createdAt' => [$this->store->legacy ? 'Created' : 'Started', 'timestamp', 'stacked']];
        $last = ['lastActivityAt' => ['Last activity', 'timestamp', 'md']];
        if ($screen === 'failures') {
            $fields['failure'] = ['Error', 'error'];
            if (!$compact) {
                $fields += ['currentEntry' => ['Failed in', 'entry', 'md'], 'tries' => ['Tries', 'count', 'stacked']] + $started;
            }
            $fields += $this->store->legacy ? $last : ['finishedAt' => ['Failed', 'timestamp', 'sm']];
        } elseif ($screen === 'waiting') {
            $fields += ['status' => ['Status', 'status'], 'waitingFor' => ['Waiting for']] + $last;
        } else {
            $fields += ['status' => ['Status', 'status'], 'currentEntry' => ['Current entry', 'entry', 'md'],
                'tries' => ['Tries', 'count', 'stacked']] + $started;
            $fields += $this->store->legacy ? $last : ['lastActivityAt' => ['Last activity', 'timestamp', 'stacked'], 'durationMs' => ['Duration', 'duration', 'sm']];
            if (!$compact) {
                $fields['failure'] = ['Failure', 'error', 'lg'];
            }
        }
        $empty = match ($screen) {
            'failures' => 'No failed runs', 'waiting' => 'No waiting runs', default => 'No runs yet',
        };

        return self::table($screen, $fields, 'id', Panel::base().'/runs/{key}', $empty, $filters);
    }

    private function range(): ?string
    {
        $range = $this->request->query('range');

        return is_string($range) && isset(self::RANGES[$range]) ? $range : null;
    }

    private function period(?string $range): Builder
    {
        $query = $this->store->query();
        if ($range) {
            $this->store->window($query, $range, now());
        }

        return $query;
    }

    private function summaries($rows): array
    {
        return $rows->map(fn ($row) => RunPresenter::summary(
            $this->store->legacy ? LegacyRunView::row($row) : RunView::row($row)
        ))->values()->all();
    }

    private static function options(array $values): array
    {
        $options = [];
        foreach ($values as $key => $label) {
            $options[] = ['value' => (string) $key, 'label' => $label, 'count' => null];
        }

        return $options;
    }

    private function text(string $key): ?string
    {
        $input = $this->request->query($key);

        return is_string($input) && trim($input) !== '' ? mb_substr(trim($input), 0, 255) : null;
    }

    public function listing(string $screen, int $perPage = 25, bool $report = false): array
    {
        $statuses = $this->store->legacy ? LegacyRunView::STATUSES : self::STATUSES;
        $status = $this->text('status');
        $activity = $this->text('activity');
        $filters = [
            'activity' => !$this->store->legacy && $screen === 'waiting' && isset(self::WAITS[$activity]) ? $activity : null,
            'search' => $this->text('search') ?? $this->text('q'), 'workflow' => $this->text('workflow'),
            'status' => $screen === 'runs' && in_array($status, $statuses, true) ? $status : null,
            'range' => $this->range(), 'cursor' => $report ? null : $this->text('cursor'),
            'attribute' => null, 'perPage' => $perPage,
        ];
        $controls = [];
        $filter = static function ($key, $label, $options = []) use (&$controls, $filters) {
            $controls[] = ['key' => $key, 'label' => $label, 'value' => $filters[$key],
                'kind' => $key === 'search' ? 'search' : 'select', 'options' => self::options($options)];
        };
        $filter('search', 'Search');
        if ($screen === 'runs') {
            $filter('status', 'Status', array_combine($statuses, array_map('ucfirst', $statuses)));
        }
        if ($screen === 'waiting' && !$this->store->legacy) {
            $filter('activity', 'Activity', ['awaitingResume' => 'Awaiting resume', 'sleeping' => 'Sleeping', 'retryScheduled' => 'Retry scheduled']);
        }
        $column = $this->store->typeColumn;
        $rows = Panel::read(function () use ($column, $filter, $filters, $screen, $perPage) {
            $names = $this->store->query()->distinct()->orderBy($column)->limit(500)->pluck($column)->all();
            if ($filters['workflow'] && !in_array($filters['workflow'], $names, true)) {
                $names[] = $filters['workflow'];
            }
            $filter('workflow', 'Workflow', array_combine($names, $names));
            $filter('range', 'Created', self::RANGES);
            $query = $this->period($filters['range']);
            if ($screen === 'waiting') {
                if ($filters['activity']) {
                    $query->where('status', 'waiting')->when($filters['activity'] === 'retryScheduled',
                        fn ($q) => $q->whereHas('tasks', fn ($tasks) => Dashboard::retryTasks($tasks)),
                        fn ($q) => $q->whereHas('summary', fn ($summary) => $summary->whereIn('wait_kind', self::WAITS[$filters['activity']])));
                } else {
                    $query->whereIn('status', $this->store->legacy ? ['waiting', 'pending', 'created'] : ['waiting', 'pending']);
                }
            } elseif ($screen === 'failures' || $filters['status']) {
                $query->where('status', $screen === 'failures' ? 'failed' : $filters['status']);
            }
            if ($filters['workflow'] !== null) {
                $query->where($column, $filters['workflow']);
            }
            if (($term = $filters['search']) !== null) {
                $query->where(function ($sub) use ($term, $column) {
                    $sub->whereLike($column, "%$term%");
                    if (!$this->store->legacy) {
                        $sub->orWhereLike('id', "%$term%")->orWhereLike('workflow_instance_id', "%$term%");
                    } elseif (ctype_digit($term) && strlen($term) <= 19) {
                        $sub->orWhere('id', $term);
                    }
                });
            }
            $total = (clone $query)->count();
            $cursor = self::cursor($filters['cursor'], ['created_at', 'id']);
            $page = $this->store->rows($query)->cursorPaginate($perPage, ['*'], 'cursor', $cursor ?? '');
            // Eloquent casts timestamps to Carbon. Its default string representation loses microseconds.
            $last = $page->getCollection()->last();
            $next = $page->hasMorePages() ? new Cursor(['created_at' => $last->getRawOriginal('created_at'), 'id' => $last->getKey()]) : null;

            return ['items' => $this->summaries($page->getCollection()), 'perPage' => $perPage,
                'nextCursor' => $next?->encode(), 'total' => RunPresenter::known($total)];
        });

        return ['table' => $this->runTable($screen, $controls), 'filters' => $filters, 'rows' => $rows, 'pollSeconds' => Panel::poll()];
    }

    public static function cursor(?string $token, array $columns): ?Cursor
    {
        if (!$token) {
            return null;
        }
        $values = json_decode(base64_decode(strtr($token, '-_', '+/'), true) ?: '', true);
        if (!is_array($values) || ($values['_pointsToNextItems'] ?? null) !== true) {
            return null;
        }
        $parameters = [];
        foreach ($columns as $column) {
            if (!is_scalar($values[$column] ?? null)) {
                return null;
            }
            $parameters[$column] = $values[$column];
        }

        return new Cursor($parameters, true);
    }

    public function overview(): array
    {
        $range = $this->request->query('range') === 'all' ? 'all' : ($this->range() ?? '24h');

        return ['range' => $range, 'ranges' => self::options(['1h' => '1h', '24h' => '24h', '7d' => '7d', '30d' => '30d', 'all' => 'All']),
            'runsTable' => $this->runTable('runs', [], true), 'failuresTable' => $this->runTable('failures', [], true),
            'pollSeconds' => Panel::poll()] + ($this->request->hasHeader('X-Inertia-Partial-Data')
                ? ['overview' => Panel::read(fn () => $this->metrics($range))] : []);
    }

    private function metrics(string $range): array
    {
        $query = $this->store->query();
        $now = now();
        $start = $range === 'all' ? null : $this->store->window($query, $range, $now);
        $created = (clone $query)->groupBy('status')->select('status')->selectRaw('count(*) as n')->toBase()->pluck('n', 'status')->all();
        $active = ['running' => $this->store->query()->where('status', 'running')->count()];
        $durations = [];
        $retried = null;
        $bounds = [];
        if (!$this->store->legacy) {
            $summary = $this->store->query()->getModel()->summary()->getRelated();
            $groups = $summary->newQuery()->whereIn('id', $this->store->query()->where('status', 'waiting')->select('id'))
                ->select('wait_kind')->selectRaw('count(*) as n')->groupBy('wait_kind')->toBase()->get();
            foreach ($groups as $group) {
                $key = RunPresenter::activity('waiting', $group->wait_kind);
                $active[$key] = ($active[$key] ?? 0) + $group->n;
            }
            $active['retryScheduled'] = $this->store->query()->where('status', 'waiting')
                ->whereHas('tasks', fn ($tasks) => Dashboard::retryTasks($tasks))->count();
            $closed = $this->store->query()->whereNotNull('closed_at')->whereNotNull('created_at')
                ->when($start, fn ($q) => $q->whereBetween('closed_at', [$start->format('Y-m-d H:i:s.u'), $now->format('Y-m-d H:i:s.u')]))
                ->latest('closed_at')->limit(5001)->get(['created_at', 'closed_at']);
            if ($closed->count() > 5000) {
                $closed->pop();
                $bounds[] = self::bound('durations', 'Durations', 5000);
            }
            $durations = $closed->map(fn ($run) => RunPresenter::ms($run->created_at, $run->closed_at))->sort()->values()->all();
            $retried = $query->getModel()->activityExecutions()->getRelated()->newQuery()
                ->whereIn('workflow_run_id', (clone $query)->select('id'))->where('attempt_count', '>', 1)->count();
        }
        $count = count($durations);
        $percentile = fn ($p) => RunPresenter::known($durations[(int) ceil($p * $count) - 1] ?? null);
        $failures = $this->store->rows((clone $query)->where('status', 'failed'))->limit(5)->get();
        $runs = $this->store->rows(clone $query)->limit(6)->get();
        $workflows = $this->totals($query, $bounds);
        $overview = [
            'range' => $range, 'since' => RunPresenter::known($start), 'createdByStatus' => (object) $created, 'activeByActivity' => $active,
            'retriedSteps' => $retried, 'durations' => ['count' => $count, 'p50Ms' => $percentile(.5), 'p95Ms' => $percentile(.95), 'maxMs' => $percentile(1)],
            'recentFailures' => $this->summaries($failures), 'recentRuns' => $this->summaries($runs),
            'workflows' => $workflows, 'bounds' => $bounds,
            'aggregation' => [
                'Right now counts active runs of any age. Wait types come from the workflow summary.',
                'The selected range filters runs by creation time and uses their current status.',
                $this->store->legacy ? 'Legacy workflows do not record exact finish times, attempts or wait types.' :
                    'Durations measure creation to finish for runs that ended in this range. Retried steps count activities with multiple attempts in runs created in the range.',
            ],
        ];

        return ['overview' => $overview, 'stats' => $this->stats($active, $created, $range)];
    }

    private function stats(array $active, array $created, string $range): array
    {
        $base = Panel::base();
        $suffix = $range === 'all' ? '' : '&range='.$range;
        $during = $range === 'all' ? 'at any time' : 'in the '.strtolower(self::RANGES[$range]);
        $stats = [];
        foreach ([
            ['running', 'Running', 'info', '/runs?status=running', 'Runs currently in the running state, however long ago they started.'],
            ['awaitingResume', 'Awaiting resume', 'info', '/waiting?activity=awaitingResume', 'Runs suspended until something resumes them, such as an approval, right now.'],
            ['sleeping', 'Sleeping', 'info', '/waiting?activity=sleeping', 'Runs suspended on a sleep right now, until their scheduled wake time.'],
            ['retryScheduled', 'Retry scheduled', 'warning', '/waiting?activity=retryScheduled', 'Runs with a failed step waiting out its backoff before another try, right now.'],
            ['failed', 'Failed', 'danger', '/failures'.($suffix ? '?range='.$range : ''), "Runs created $during whose status is failed."],
            ['completed', 'Completed', 'success', '/runs?status=completed'.$suffix, "Runs created $during whose status is completed."],
            ['cancelled', 'Cancelled', 'neutral', '/runs?status=cancelled'.$suffix, "Runs created $during whose status is cancelled."],
        ] as [$key, $label, $tone, $url, $counts]) {
            $unsupported = $this->store->legacy && !in_array($key, ['running', 'completed', 'failed']);
            $value = $unsupported ? null : (int) ($active[$key] ?? $created[$key] ?? 0);
            $href = $unsupported ? null : $base.$url;
            if ($unsupported) {
                $counts = 'This count is unavailable in the legacy workflow store.';
            }
            $stats[] = compact('key', 'label', 'tone', 'href', 'counts', 'value');
        }

        return $stats;
    }

    public static function bound(string $id, string $label, int $limit): array
    {
        return compact('id', 'label', 'limit') + ['completeness' => 'partial', 'returned' => $limit, 'total' => RunPresenter::unknown(),
            'nextCursor' => null, 'window' => null, 'reason' => "Showing a sample of $limit records."];
    }

    private function totals(Builder $query, array &$bounds): array
    {
        $column = $this->store->typeColumn;
        $names = (clone $query)->distinct()->orderBy($column)->limit(201)->pluck($column);
        if ($names->count() > 200) {
            $names->pop();
            $bounds[] = self::bound('workflows', 'Workflows', 200);
        }
        $records = (clone $query)->whereIn($column, $names)->select([$column, 'status'])
            ->selectRaw('COUNT(*) AS n, MIN(created_at) AS earliest, MAX(created_at) AS latest')
            ->groupBy($column, 'status')->orderBy($column)->toBase()->get();
        $totals = [];
        foreach ($records->groupBy($column) as $name => $rows) {
            $totals[] = ['workflow' => (string) $name, 'byStatus' => $rows->pluck('n', 'status')->map(fn ($v) => (int) $v)->all(),
                'firstSeen' => RunPresenter::known($rows->min('earliest') ? Carbon::parse($rows->min('earliest')) : null),
                'lastSeen' => RunPresenter::known($rows->max('latest') ? Carbon::parse($rows->max('latest')) : null)];
        }

        return $totals;
    }

    public function definitions(): array
    {
        $table = self::table('workflows', [
            'name' => ['Workflow'], 'runs' => ['Runs', 'count'], 'byStatus' => ['By status', 'text', 'sm'],
            'observedEntries' => ['Observed steps', 'text', 'md'], 'firstSeen' => ['First run', 'timestamp', 'lg'], 'lastSeen' => ['Latest run', 'timestamp', 'sm'],
        ], 'name', Panel::base().'/runs?workflow={key}', 'No workflows yet');
        $rows = Panel::read(function () {
            $bounds = [];
            $items = $this->totals($this->store->query(), $bounds);
            $column = $this->store->typeColumn;
            $ranked = $this->store->query()->whereIn($column, array_column($items, 'workflow'))->select(['id', $column])
                ->selectRaw("ROW_NUMBER() OVER (PARTITION BY $column ORDER BY created_at DESC, id DESC) AS position_in_type");
            $ids = $ranked->getModel()->getConnection()->query()->fromSub($ranked, 'ranked')
                ->where('position_in_type', '<=', 20)->pluck('id');
            $relation = $this->store->legacy ? 'logs' : 'activityExecutions';
            $fields = $this->store->legacy ? ['stored_workflow_id', 'class'] : ['workflow_run_id', 'activity_type'];
            $runs = $this->store->query()->whereIn('id', $ids)->select(['id', $column])
                ->with([$relation => fn ($q) => $q->select($fields)->limit(100)])->oldest('created_at')->get()->groupBy($column);
            foreach ($items as &$item) {
                $name = $item['workflow'];
                $steps = $runs->get($name, collect())->flatMap(fn ($run) => $run->$relation->pluck($fields[1]))->unique()->values();
                $item += ['name' => $name, 'registered' => RunPresenter::unknown(), 'runs' => array_sum($item['byStatus']), 'observedEntries' => $steps];
            }

            return compact('items', 'bounds');
        });

        return ['table' => $table, 'rows' => $rows, 'pollSeconds' => Panel::poll()];
    }
}
