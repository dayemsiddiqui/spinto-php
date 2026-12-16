<?php

declare(strict_types=1);

namespace Spinto;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Panel
{
    public const NAVIGATION = [
        'overview' => ['Overview', 'squares-2x2', null],
        'runs' => ['Runs', 'queue-list', 'Workflows'],
        'failures' => ['Failures', 'exclamation-triangle', 'Workflows'],
        'waiting' => ['Waiting', 'pause-circle', 'Workflows'],
        'workflows' => ['Definitions', 'rectangle-stack', 'Workflows'],
        'verification' => ['Verification', 'check-badge', 'Workflows'],
        'queues' => ['Queues', 'inbox-stack', 'Queues'],
        'failed-jobs' => ['Failed jobs', 'exclamation-circle', 'Queues'],
        'batches' => ['Batches', 'rectangle-group', 'Queues'],
        'workers' => ['Workers', 'cpu-chip', 'Queues'],
        'traces' => ['Traces', 'bars-3-bottom-left', 'Queues'],
        'environment' => ['Environment', 'server-stack', null],
    ];

    public function __construct(private Dashboard $store)
    {
    }

    public static function base(): string
    {
        return rtrim(parse_url(route('spinto.home'), PHP_URL_PATH), '/');
    }

    public static function poll(): int
    {
        return max(5, (int) config('spinto.poll_seconds'));
    }

    public static function ok(mixed $value): array
    {
        return ['state' => 'ok', 'value' => $value];
    }

    public static function unavailable(string $title, string $hint): array
    {
        return ['state' => 'error', 'error' => ['kind' => 'listingUnsupported', 'title' => $title, 'hint' => $hint, 'missing' => []]];
    }

    public static function read(callable $resolve): array
    {
        try {
            return self::ok($resolve());
        } catch (QueryException $e) {
            report($e);

            return self::unavailable('Could not read the store', 'Check the selected runtime, database connection and migrations.');
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 503) {
                throw $e;
            }

            return self::unavailable('Records unavailable', $e->getMessage());
        }
    }

    public function page(WorkflowPages $workflows, Operations $operations, string $screen = 'overview')
    {
        $props = match ($screen) {
            'overview' => $workflows->overview(),
            'runs', 'waiting', 'failures' => $workflows->listing($screen),
            'workflows' => $workflows->definitions(),
            default => $operations->page($screen),
        };
        $component = match ($screen) {
            'overview' => 'Overview', 'environment' => 'Environment', 'failed-jobs' => 'FailedJobs/Index',
            default => ucfirst($screen).'/Index',
        };

        return $this->render($component, $props);
    }

    public function run(string $id)
    {
        $start = now();
        try {
            $result = self::read(fn () => RunPresenter::detail($this->store->detail($id), $start));
        } catch (ModelNotFoundException) {
            $result = self::ok(null);
        }
        $detail = $result['value'] ?? null;
        $selected = request()->query('entry', request()->query('step'));
        $known = is_string($selected) && in_array($selected, array_column($detail['graph']['nodes'] ?? [], 'id'), true);
        if (request()->hasHeader('X-Inertia-Partial-Data') && !$detail) {
            abort(isset($result['error']) ? 503 : 404);
        }

        return $this->render('Runs/Show', [
            'runId' => $id, 'detail' => $detail, 'attempts' => $detail ? self::ok(Execution::attempts($detail)) : null, 'pollMs' => self::poll() * 1000,
            'selected' => $known ? $selected : null,
            'unknownEntry' => !$known && is_string($selected) ? Display::text($selected) : null,
            'missing' => $detail ? null : 'absent', 'unreadable' => $result['error'] ?? null,
        ]);
    }

    public function batch(Operations $operations, string $batch)
    {
        return $this->render('Batches/Show', $operations->batch($batch));
    }

    public function failedJob(Operations $operations, string $job)
    {
        return $this->render('FailedJobs/Show', $operations->failedJob($job));
    }

    public function report(Reports $reports, string $kind, ?string $id = null)
    {
        abort_unless(($kind === 'run') === ($id !== null), 404);
        $props = $reports->make($kind, $id);
        if (request()->query('format') === 'json') {
            return response()->json($props['report'], 200, [
                'Content-Disposition' => 'attachment; filename="spinto-'.$kind.'.json"',
            ]);
        }

        return $this->render('Reports/'.(in_array($kind, ['waiting', 'failures']) ? 'Runs' : ucfirst($kind)), $props);
    }

    private function render(string $component, array $props)
    {
        $path = self::base();
        $navigation = [];
        foreach (self::NAVIGATION as $key => [$label, $icon, $group]) {
            $href = $key === 'overview' ? $path : $path.'/'.$key;
            $navigation[] = compact('key', 'label', 'icon', 'group', 'href') + ['badge' => null];
        }
        $props += ['errors' => (object) [], 'spinto' => [
            'id' => 'spinto', 'brand' => config('spinto.demo') ? 'Spinto · Demo' : 'Spinto', 'path' => $path, 'navigation' => $navigation,
            'contractVersion' => 'spinto.v1', 'readOnly' => true,
            'payloads' => config('spinto.show_payloads') && !$this->store->legacy ? 'redacted' : 'hidden',
        ]];

        // Isolate this Inertia app from the host application's shared props and asset version.
        $visit = request()->hasHeader('X-Spinto') || request()->hasHeader('X-Inertia');
        $only = request()->header('X-Inertia-Partial-Data');
        if ($visit && $only && request()->header('X-Inertia-Partial-Component') === $component) {
            $props = array_intersect_key($props, array_flip(explode(',', $only)));
        }
        $page = [
            'component' => $component, 'props' => $props, 'url' => request()->getRequestUri(),
            'version' => (string) filemtime(__DIR__.'/../dist/app.js'), 'clearHistory' => false, 'encryptHistory' => false,
        ];
        if ($component === 'Overview' && !$only) {
            $page['deferredProps'] = ['default' => ['overview']];
        }
        $headers = ['Vary' => 'X-Spinto, X-Inertia'];
        if ($visit) {
            return response()->json($page, 200, $headers + ['X-Inertia' => 'true']);
        }

        $nonce = base64_encode(random_bytes(18));

        return response()->view('spinto::app', compact('page', 'nonce'), 200, $headers);
    }
}
