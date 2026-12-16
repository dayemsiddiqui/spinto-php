<?php

declare(strict_types=1);

namespace Spinto;

use Illuminate\Support\Str;

/** Printable pages and JSON use the same projections and access checks as the panel. */
final class Reports
{
    private const RUN = ['graph' => 'Execution graph', 'timeline' => 'Timeline', 'entries' => 'Journal',
        'attempts' => 'Attempt tree', 'waits' => 'Waits', 'checks' => 'Checks', 'payloads' => 'Payloads'];
    private const LIST = ['summary' => 'Summary', 'runs' => 'Runs'];
    private const QUEUES = ['queues' => 'Queue depth', 'failedJobs' => 'Failed jobs', 'batches' => 'Batches', 'payloads' => 'Failed job payloads'];

    public function __construct(private Dashboard $store, private WorkflowPages $workflows, private Operations $operations)
    {
    }

    public static function requested(string $section): bool
    {
        $input = request()->query('sections');

        return $input === null ? $section !== 'payloads' : is_string($input) && in_array($section, explode(',', $input), true);
    }

    public function make(string $kind, ?string $id): array
    {
        $labels = match ($kind) {
            'run' => self::RUN,
            'queues' => self::QUEUES,
            'environment' => ['capabilities' => 'Capabilities'],
            default => self::LIST,
        };
        $include = $omitted = $records = $tables = $filters = $sources = [];
        foreach ($labels as $key => $label) {
            if (!self::requested($key)) {
                $omitted[$key] = 'Not selected.';
            } elseif ($key === 'payloads' && ($this->store->legacy || !config('spinto.show_payloads'))) {
                $omitted[$key] = 'Hidden by the application.';
            } else {
                $include[$key] = true;
            }
        }

        $limit = max(1, min(1000, request()->integer('rows', 100)));
        $title = ucfirst($kind);
        $readAt = now();
        if ($kind === 'run') {
            abort_unless($this->store->legacy ? ctype_digit($id) : Str::isUlid($id), 404);
            $detail = RunPresenter::detail($this->store->detail($id), $readAt);
            $title = $detail['run']['workflow'].' · '.$id;
            $records = array_intersect_key($detail, array_flip(['run', 'error', 'contextKeys', 'facts']));
            $sources[] = $records['run']['provenance'];
            foreach (['graph', 'timeline', 'waits'] as $key) {
                if (isset($include[$key])) {
                    $records[$key] = $detail[$key];
                }
            }
            if (isset($include['checks'])) {
                $records['evidence'] = $detail['evidence'];
            }
            if (isset($include['attempts'])) {
                $tree = Execution::attempts($detail);
                if ($tree) {
                    $records['attemptTree'] = $tree;
                } else {
                    $omitted['attempts'] = 'No activity attempts were recorded.';
                }
            }
            if (isset($include['payloads'])) {
                $records += ['input' => $detail['input'], 'output' => $detail['output']];
            }
            if (array_intersect_key($include, array_flip(['graph', 'timeline', 'entries', 'payloads']))) {
                // Graph and timeline labels refer to entries by index. Their outputs require a separate opt-in.
                $records['entries'] = array_map(function ($entry) use ($include) {
                    if (!isset($include['payloads'])) {
                        $entry['output'] = ['state' => 'redacted', 'reason' => 'Left out of this report.'];
                    }

                    return $entry;
                }, $detail['entries']);
            }
        } elseif ($kind === 'environment') {
            if (isset($include['capabilities'])) {
                $outcome = $this->operations->page('environment')['capabilities'];
                if (isset($outcome['error'])) {
                    $omitted['capabilities'] = $outcome['error']['hint'];
                } else {
                    $records['capabilities'] = $outcome['value'];
                }
            }
        } elseif ($kind === 'queues') {
            if (isset($include['queues'])) {
                $queue = $this->operations->page('queues');
                $tables['queues'] = $queue['table'];
                if (!$queue['rows']) {
                    $omitted['queues'] = $queue['table']['emptyState']['body'];
                } else {
                    $records['queues'] = $queue['rows'];
                    $sources = array_column($queue['rows'], 'provenance');
                }
            }
            if (isset($include['failedJobs']) || isset($include['payloads'])) {
                $failed = $this->operations->page('failed-jobs', $limit, true);
                $tables['failedJobs'] = $failed['table'];
                $filters = $this->filters($failed['table']);
                $value = $failed['jobs']['value'] ?? null;
                if (($value['page']['state'] ?? '') !== 'value') {
                    $omitted['failedJobs'] = $value['page']['reason'] ?? $failed['jobs']['error']['hint'];
                    $omitted['payloads'] = $omitted['failedJobs'];
                } else {
                    $records['failedJobs'] = $value;
                    if (isset($value['page']['value']['items'][0])) {
                        $sources[] = $value['page']['value']['items'][0]['provenance'];
                    }
                }
            }
            if (isset($include['batches'])) {
                $batch = $this->operations->page('batches', $limit, true);
                $tables['batches'] = $batch['table'];
                if (isset($batch['rows']['error'])) {
                    $omitted['batches'] = $batch['rows']['error']['hint'];
                } else {
                    $records['batches'] = $batch['rows']['value'];
                    if (isset($records['batches']['items'][0])) {
                        $sources[] = $records['batches']['items'][0]['provenance'];
                    }
                }
            }
        } else {
            $list = $this->workflows->listing($kind, $limit, true);
            $tables['runs'] = $list['table'];
            $filters = $this->filters($list['table']);
            if (isset($list['rows']['error'])) {
                $omitted = array_fill_keys(array_keys($labels), $list['rows']['error']['hint']);
            } else {
                $page = $list['rows']['value'];
                $items = $page['items'];
                if (isset($include['summary'])) {
                    $records['summary'] = ['runs' => count($items), 'byStatus' => (object) array_count_values(array_column($items, 'status')),
                        'byWorkflow' => (object) array_count_values(array_column($items, 'workflow'))];
                }
                if (isset($include['runs'])) {
                    $records['runs'] = $page;
                }
                if ($items && $records) {
                    $sources[] = $items[0]['provenance'];
                }
            }
        }
        if (in_array($kind, ['queues', 'runs', 'waiting', 'failures'], true)) {
            $filters[] = ['key' => 'rows', 'label' => 'Rows', 'value' => (string) $limit, 'text' => (string) $limit];
        }
        $report = compact('title', 'kind', 'filters', 'readAt') + ['application' => config('app.name'), 'contractVersion' => 'spinto.v1',
            'payloads' => isset($include['payloads']) && !isset($omitted['payloads']) ? 'redacted' : 'hidden',
            'provenance' => $sources, 'sections' => [], 'omitted' => [], 'records' => (object) $records];
        foreach ($labels as $key => $label) {
            $reason = $omitted[$key] ?? null;
            $report[$reason ? 'omitted' : 'sections'][] = compact('key', 'label', 'reason');
        }

        return compact('report', 'tables');
    }

    private function filters(array $table): array
    {
        $filters = [];
        foreach ($table['filters'] as $filter) {
            if ($filter['value'] !== null) {
                $options = array_column($filter['options'], 'label', 'value');
                $filters[] = ['key' => $filter['key'], 'label' => $filter['label'], 'value' => $filter['value'],
                    'text' => $options[$filter['value']] ?? $filter['value']];
            }
        }

        return $filters;
    }
}
