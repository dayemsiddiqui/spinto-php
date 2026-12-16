<?php

declare(strict_types=1);

namespace Spinto;

use Composer\InstalledVersions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Support\ConfiguredV2Models;
use Workflow\V2\Support\NamespaceScope;

final class Dashboard
{
    private const WINDOWS = ['1h' => 3600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];

    public readonly bool $legacy;
    public readonly string $typeColumn;

    public function __construct()
    {
        $this->legacy = config('spinto.runtime') === 'v1';
        $this->typeColumn = $this->legacy ? 'class' : 'workflow_type';
    }

    public function asset(string $file)
    {
        $path = __DIR__.'/../dist/'.$file;
        abort_unless(is_file($path), 404);
        $type = match (pathinfo($file, PATHINFO_EXTENSION)) {
            'js' => 'text/javascript',
            'css' => 'text/css',
            'woff2' => 'font/woff2',
        };

        return response()->file($path, ['Content-Type' => $type]);
    }

    public function query(): Builder
    {
        if ($this->legacy) {
            return LegacyRunView::query();
        }

        // Older versions have no namespace boundary. Never fall back to an unscoped query.
        abort_unless(
            config('spinto.runtime') === 'v2'
            && class_exists(NamespaceScope::class)
            && version_compare(InstalledVersions::getVersion('durable-workflow/workflow'), '2.42.0', '>='),
            503, 'Check SPINTO_RUNTIME. The v2 dashboard requires Durable Workflow 2.42 or newer.'
        );
        $query = ConfiguredV2Models::query('run_model', WorkflowRun::class);
        NamespaceScope::configured()->apply($query);

        return $query;
    }

    public function window(Builder $query, string $range, Carbon $now): Carbon
    {
        $start = $now->copy()->subSeconds(self::WINDOWS[$range]);
        $query->whereBetween('created_at', [$start->format('Y-m-d H:i:s.u'), $now->format('Y-m-d H:i:s.u')]);

        return $start;
    }

    public function overview(Request $request): array
    {
        $range = $request->validate(['range' => [Rule::in(array_keys(self::WINDOWS))]])['range'] ?? '24h';
        $now = now();
        $runs = $this->query();
        $start = $this->window($runs, $range, $now);
        $size = match ($range) {
            '1h' => 60, '24h' => 48, '7d' => 56, '30d' => 60,
        };
        $seconds = (int) (self::WINDOWS[$range] / $size);

        // Bound the result to one row per bucket and status on every Laravel SQL driver.
        $boundaries = [];
        for ($i = 1; $i < $size; $i++) {
            $boundaries[] = $start->copy()->addSeconds($i * $seconds)->format('Y-m-d H:i:s.u');
        }
        $case = 'CASE ';
        foreach ($boundaries as $i => $time) {
            $case .= "WHEN created_at < ? THEN $i ";
        }
        $case .= 'ELSE '.($size - 1).' END AS bucket';
        $grouped = (clone $runs)->select('status')->selectRaw($case, $boundaries);
        $rows = $runs->getModel()->getConnection()->query()->fromSub($grouped, 'periods')
            ->select('bucket', 'status')->selectRaw('count(*) as aggregate')->groupBy('bucket', 'status')->get();
        $buckets = array_fill(0, $size, ['total' => 0, 'failed' => 0]);
        $counts = ['total' => 0];
        foreach ($rows as $row) {
            $count = (int) $row->aggregate;
            $counts[$row->status] = ($counts[$row->status] ?? 0) + $count;
            $counts['total'] += $count;
            $buckets[$row->bucket]['total'] += $count;
            if ($row->status === 'failed') {
                $buckets[$row->bucket]['failed'] += $count;
            }
        }

        return [
            'counts' => $counts, 'buckets' => $buckets, 'start' => $start, 'seconds' => $seconds,
            'runs' => $this->rows($runs)->limit(8)->get()->map($this->legacy ? LegacyRunView::row(...) : RunView::row(...)),
        ];
    }

    public function runs(Request $request): array
    {
        $filters = $request->validate([
            'range' => [Rule::in(array_keys(self::WINDOWS))],
            'status' => [$this->legacy ? Rule::in(LegacyRunView::STATUSES) : Rule::enum(RunStatus::class)],
            'q' => ['nullable', 'string', 'max:255'],
            'workflow' => ['string', 'max:255'],
            'page' => ['integer', 'min:1', 'max:1000000'],
        ]);
        $query = $this->query();
        if (isset($filters['range'])) {
            $this->window($query, $filters['range'], now());
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['workflow'])) {
            $query->where($this->typeColumn, $filters['workflow']);
        }
        if (($q = $filters['q'] ?? '') !== '') {
            $query->where(function (Builder $sub) use ($q) {
                $sub->whereLike($this->typeColumn, "%$q%");
                if (!$this->legacy) {
                    $sub->orWhereLike('id', "%$q%")->orWhereLike('workflow_instance_id', "%$q%");
                } elseif (ctype_digit($q) && strlen($q) <= 19) {
                    $sub->orWhere('id', $q);
                }
            });
        }
        $results = $this->rows($query)->paginate(25);

        return [
            'runs' => $results->getCollection()->map($this->legacy ? LegacyRunView::row(...) : RunView::row(...)),
            'total' => $results->total(), 'pages' => $results->lastPage(), 'page' => $results->currentPage(),
        ];
    }

    /** A pending activity alone might be on its first dispatch. A ready retry task is explicit. */
    public static function retryTasks($tasks)
    {
        return $tasks->where('task_type', 'activity')->where('status', 'ready')
            ->whereNotNull('payload->retry_after_attempt_id')
            ->select(['workflow_run_id', 'available_at', 'attempt_count', 'payload->activity_execution_id as activity_id']);
    }

    public function rows(Builder $query): Builder
    {
        if ($this->legacy) {
            return LegacyRunView::rows($query);
        }

        return $query->select(['id', 'workflow_type', 'workflow_instance_id', 'status', 'created_at', 'started_at', 'closed_at', 'queue', 'updated_at', 'last_progress_at', 'details_pruned_at'])
            ->with([
                'summary:id,wait_kind,wait_reason,wait_deadline_at',
                'tasks' => fn ($tasks) => self::retryTasks($tasks)->limit(1),
                'activityExecutions' => fn ($steps) => $steps->select('workflow_run_id', 'activity_type', 'id', 'sequence', 'attempt_count', 'status', 'created_at', 'closed_at')
                    ->reorder('sequence', 'desc')->limit(1),
                'failures' => fn ($errors) => $errors->select('workflow_run_id', 'exception_class', 'message')->limit(1),
            ])->latest('created_at')->latest('id');
    }

    public function workflows(Request $request): array
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:255'], 'page' => ['integer', 'min:1', 'max:1000000']]);
        $query = $this->query()->select($this->typeColumn.' as workflow_type')->selectRaw("COUNT(*) AS total, MAX(created_at) AS recent,
            SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
            SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
            SUM(CASE WHEN status = 'waiting' THEN 1 ELSE 0 END) AS waiting")
            ->groupBy($this->typeColumn)->orderByDesc('recent')->orderBy($this->typeColumn);
        if (($q = $filters['q'] ?? '') !== '') {
            $query->whereLike($this->typeColumn, "%$q%");
        }
        $results = $query->toBase()->paginate(25);

        return [
            'workflows' => $results->getCollection()->map(fn ($row) => [
                'name' => $row->workflow_type, 'total' => (int) $row->total, 'completed' => (int) $row->completed,
                'failed' => (int) $row->failed, 'waiting' => (int) $row->waiting,
                'last' => $row->recent ? Carbon::parse($row->recent) : null,
            ]),
            'total' => $results->total(), 'pages' => $results->lastPage(), 'page' => $results->currentPage(),
        ];
    }

    public function detail(string $id): array
    {
        if ($this->legacy) {
            return LegacyRunView::detail($this->query()->select(LegacyRunView::COLUMNS)->findOrFail($id));
        }

        $query = $this->query()->select([
            'id', 'workflow_instance_id', 'workflow_type', 'run_number', 'namespace', 'status',
            'connection', 'queue', 'started_at', 'closed_at', 'created_at', 'closed_reason', 'updated_at', 'last_progress_at',
            'details_pruned_at', 'payload_codec', 'output_payload_codec',
        ]);
        $run = Display::selectPayloads($query, 'arguments', 'output')->findOrFail($id);

        return RunView::detail($run);
    }
}
