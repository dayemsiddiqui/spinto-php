<?php

declare(strict_types=1);

namespace Spinto;

/** Evaluate configured expectations at read time. Never change a run's outcome. */
final class Verification
{
    private const WINDOW = 20;

    private static function rules(string $workflow): array
    {
        $config = config('spinto.expectations', [])[$workflow] ?? [];
        $rules = [];
        if (is_string($config['status'] ?? null)) {
            $rules['status'] = ['Finishes as '.$config['status'], $config['status']];
        }
        if (is_int($config['max_duration_ms'] ?? null)) {
            $rules['durationMs'] = ['Finishes within '.$config['max_duration_ms'].' ms', $config['max_duration_ms']];
        }

        return $rules;
    }

    public static function checks(array $run): array
    {
        $checks = [];
        foreach (self::rules($run['workflow']) as $key => [$label, $expected]) {
            $observed = $run[$key];
            $outcome = match (true) {
                !$run['durationIsFinal'] => 'notRun',
                $observed === null => 'blocked',
                $key === 'durationMs' => $observed <= $expected ? 'pass' : 'fail',
                default => $observed === $expected ? 'pass' : 'fail',
            };
            $detail = match ($outcome) {
                'notRun' => 'The run has not finished.',
                'blocked' => 'The run has no recorded finish time.',
                default => $key === 'durationMs'
                    ? "Expected at most $expected ms. The recorded creation and finish times are $observed ms apart."
                    : "Expected $expected. The stored run status is $observed.",
            };
            $checks[] = compact('label', 'outcome', 'detail') + ['id' => 'expectation:'.$label, 'source' => 'derived'];
        }

        return $checks;
    }

    public static function fact(array $checks): array
    {
        $counts = array_count_values(array_column($checks, 'outcome')) + ['pass' => 0, 'fail' => 0, 'blocked' => 0, 'notRun' => 0];

        return ['outcome' => $counts['fail'] ? 'fail' : ($counts['blocked'] ? 'blocked' : ($counts['pass'] ? 'pass' : 'notRun')),
            'declared' => count($checks), 'passed' => $counts['pass'], 'failed' => $counts['fail'],
            'blocked' => $counts['blocked'], 'notRun' => $counts['notRun'],
            'detail' => $checks ? 'Checked against the stored run status and timestamps.' : 'No expectations were declared for this workflow.'];
    }

    public static function page(Dashboard $store): array
    {
        $workflows = Panel::read(function () use ($store) {
            $results = [];
            foreach (array_keys(config('spinto.expectations', [])) as $workflow) {
                $behaviors = array_column(self::rules($workflow), 0);
                $rows = $store->rows($store->query()->where($store->typeColumn, $workflow)
                    ->whereIn('status', ['completed', 'failed', 'cancelled', 'terminated', 'continued']))->limit(self::WINDOW)->get();
                $runs = $rows->map(function ($row) use ($store) {
                    $run = RunPresenter::summary($store->legacy ? LegacyRunView::row($row) : RunView::row($row));

                    return compact('run') + ['checks' => self::checks($run)];
                });
                $results[] = compact('workflow', 'behaviors', 'runs');
            }

            return $results;
        });

        return compact('workflows') + ['window' => self::WINDOW];
    }
}
