<?php

declare(strict_types=1);

namespace Spinto\Demo;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Workflow\Serializers\Avro;

/** Synthetic history for the isolated demo database only. Never dispatched to a worker. */
final class SampleRuns
{
    private const FLOWS = [
        'ProcessOrder' => ['ValidateOrder', 'ReserveStock', 'CalculateTax', 'ChargePayment', 'CreateShipment', 'SendReceipt'],
        'OnboardCustomer' => ['ValidateProfile', 'CreateAccount', 'ProvisionWorkspace', 'SendWelcomeEmail'],
        'GenerateInvoice' => ['CollectLineItems', 'CalculateTotal', 'RenderInvoice', 'DeliverInvoice'],
        'SyncInventory' => ['FetchProducts', 'CompareInventory', 'UpdateStock'],
        'ProcessRefund' => ['FindPayment', 'ValidateRefund', 'IssueRefund', 'NotifyCustomer'],
        'SendCampaign' => ['BuildAudience', 'PrepareTemplate', 'DeliverMessages'],
        'ExportReport' => ['QueryRecords', 'GenerateFile', 'UploadReport', 'NotifyOwner'],
        'RenewSubscription' => ['CheckPlan', 'CollectPayment', 'ExtendAccess'],
    ];

    private array $batch = [];

    public function seed(): void
    {
        mt_srand(761);
        $now = now();
        $counts = [16,20,17,23,26,24,29,21,17,20,12,16,24,22,29,36,32,35,29,24,28,22,26,35,
            41,38,46,35,28,24,26,18,17,21,19,25,23,29,34,30,39,42,34,32,37,30,25,26];
        foreach ($counts as $i => $count) {
            for ($n = 0; $n < $count; $n++) {
                $age = (47 - $i) * 1800 + mt_rand($i === 47 ? 420 : 1, 1799);
                $roll = mt_rand(1, 100);
                $status = match (true) {
                    $roll <= 3 => 'failed', $roll <= 5 => 'waiting', default => 'completed',
                };
                $this->run($now->copy()->subSeconds($age), mt_rand(0, 7), $status);
            }
        }
        for ($day = 1; $day < 30; $day++) {
            $count = mt_rand(85, 160);
            for ($n = 0; $n < $count; $n++) {
                $this->run($now->copy()->subSeconds($day * 86400 + mt_rand(0, 86399)), mt_rand(0, 7),
                    mt_rand(0, 29) === 0 ? 'failed' : 'completed');
            }
        }
        foreach ([
            [6, 0, 'running'], [22, 1, 'completed'], [46, 2, 'failed'], [65, 4, 'waiting'],
            [91, 3, 'completed'], [125, 6, 'running'], [143, 7, 'completed'], [172, 5, 'waiting'],
            [200, 0, 'completed'], [252, 1, 'running'], [264, 4, 'completed'], [286, 7, 'failed'],
            [310, 3, 'running'], [335, 2, 'completed'], [356, 6, 'completed'], [393, 4, 'running'],
        ] as [$age, $type, $status]) {
            $this->run($now->copy()->subSeconds($age), $type, $status);
        }
        $this->flush();
    }

    private function put(string $table, array $row): void
    {
        $this->batch[$table][] = $row;
        if (count($this->batch[$table]) >= 100) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        foreach ($this->batch as $table => $rows) {
            DB::table($table)->insert($rows);
        }
        $this->batch = [];
    }

    private function run(Carbon $start, int $type, string $status): void
    {
        $name = array_keys(self::FLOWS)[$type];
        $run = strtolower((string) Str::ulid($start));
        $instance = strtolower((string) Str::ulid($start));
        $queue = ['orders','customers','billing','inventory','payments','mail','reports','billing'][$type];
        $metadata = ['workflow_class' => 'App\\Workflows\\'.$name, 'workflow_type' => $name,
            'started_at' => $start->format('Y-m-d H:i:s.u'), 'created_at' => $start->format('Y-m-d H:i:s.u')];
        $number = mt_rand(10000, 99999);
        $key = ['order', 'customer', 'invoice', 'catalog', 'refund', 'campaign', 'report', 'subscription'][$type].'_id';
        $input = [$key => $number, 'region' => 'eu-west-2', 'billing_token' => 'sample-only'];
        $events = [];
        $at = fn (int $ms) => $start->copy()->addMilliseconds($ms)->format('Y-m-d H:i:s.u');
        $event = static function (string $event, int $ms, ?array $payload = null) use (&$events) {
            $events[] = [$ms, $event, $payload];
        };
        $event('WorkflowStarted', 0);
        $ms = 84;
        $steps = self::FLOWS[$name];
        $last = match ($status) {
            'completed' => count($steps), 'waiting' => 2, default => min(count($steps), $type === 0 ? 4 : 3),
        };
        $closed = in_array($status, ['completed', 'failed']);
        for ($i = 0; $i < $last; $i++) {
            $id = (string) Str::ulid();
            $state = $i === $last - 1 && $status !== 'waiting' ? $status : 'completed';
            $parallel = $type === 0 && in_array($i, [1, 2]);
            if ($parallel && $i === 1) {
                $split = $ms;
            }
            $from = $parallel ? $split : $ms;
            $retries = $i === 2 && ($type === 1 || $state === 'failed') ? 2 : 0;
            $event('ActivityScheduled', $from);
            $tick = $from + 28;
            for ($attempt = 1; $attempt <= $retries + 1; $attempt++) {
                $event('ActivityStarted', $tick);
                $outcome = $attempt <= $retries ? 'failed' : $state;
                $until = $tick + mt_rand(130, 1240);
                $attemptId = (string) Str::ulid();
                $this->put('activity_attempts', ['id' => $attemptId, 'workflow_run_id' => $run,
                    'activity_execution_id' => $id, 'status' => $outcome, 'attempt_number' => $attempt,
                    'started_at' => $at($tick), 'closed_at' => $outcome === 'running' ? null : $at($until)]);
                if ($attempt <= $retries) {
                    $tick = $until + $attempt * 1000;
                    $event('ActivityRetryScheduled', $until, [
                        'activity_attempt_id' => $attemptId, 'retry_backoff_seconds' => $attempt,
                        'retry_available_at' => $start->copy()->addMilliseconds($tick)->toJSON(),
                        'message' => 'The upstream service returned HTTP 503.',
                    ]);
                }
            }
            $ms = max($ms, $until + 54);
            $this->put('activity_executions', [
                'id' => $id, 'workflow_run_id' => $run, 'sequence' => $i + 1, 'queue' => $queue,
                'activity_class' => 'App\\Activities\\'.$steps[$i], 'activity_type' => $steps[$i],
                'status' => $state, 'attempt_count' => 1 + $retries, 'payload_codec' => 'avro',
                'created_at' => $at($from), 'started_at' => $at($from + 28),
                'closed_at' => $state === 'running' ? null : $at($until),
                'arguments' => Avro::serialize([[$key => $number]]),
                'result' => $state === 'completed' ? Avro::serialize(['ok' => true, $key => $number]) : null,
                'parallel_group_path' => $parallel ? '[{"parallel_group_id":"order-checks"}]' : null,
            ]);
            if ($state !== 'running') {
                $event('Activity'.ucfirst($state), $until);
            }
            if ($state === 'failed') {
                $this->put('workflow_failures', ['id' => (string) Str::ulid(), 'workflow_run_id' => $run,
                    'source_kind' => 'activity_execution', 'source_id' => $id, 'propagation_kind' => 'activity',
                    'exception_class' => 'UpstreamException', 'file' => $steps[$i].'.php',
                    'message' => $steps[$i].' failed. The upstream service returned HTTP 503 after '.($retries + 1).' attempt(s).',
                    'created_at' => $at($until)]);
            }
        }
        $wait = null;
        $deadline = null;
        $kind = null;
        if ($status === 'waiting') {
            $deadline = $at($ms + 86400000);
            if ($type === 5) {
                $wait = 'Scheduled delivery';
                $kind = 'timer';
                $event('TimerScheduled', $ms);
                $this->put('workflow_run_timers', ['id' => (string) Str::ulid(), 'workflow_run_id' => $run,
                    'sequence' => 3, 'status' => 'pending', 'delay_seconds' => 86400, 'fire_at' => $deadline, 'created_at' => $at($ms)]);
            } else {
                $wait = 'Awaiting approval';
                $kind = 'signal';
                $event('SignalWaitOpened', $ms);
                $this->put('workflow_run_waits', ['id' => (string) Str::ulid(), 'workflow_run_id' => $run,
                    'workflow_instance_id' => $instance, 'wait_id' => 'approval', 'position' => 3, 'sequence' => 3,
                    'kind' => 'signal', 'status' => 'open', 'summary' => $wait, 'target_name' => 'ManagerApproval',
                    'opened_at' => $at($ms), 'deadline_at' => $deadline]);
            }
        }
        if ($closed) {
            $event('Workflow'.ucfirst($status), $ms);
        }
        usort($events, fn ($a, $b) => $a[0] <=> $b[0]);
        foreach ($events as $index => [$time, $typeName, $payload]) {
            $this->put('workflow_history_events', ['id' => (string) Str::ulid(), 'workflow_run_id' => $run,
                'sequence' => $index + 1, 'event_type' => $typeName, 'recorded_at' => $at($time),
                'payload' => $payload === null ? null : json_encode($payload)]);
        }
        $this->put('workflow_instances', $metadata + ['id' => $instance, 'current_run_id' => $run, 'run_count' => 1]);
        $this->put('workflow_runs', $metadata + [
            'id' => $run, 'workflow_instance_id' => $instance, 'run_number' => 1,
            'queue' => $queue, 'connection' => 'database', 'status' => $status, 'payload_codec' => 'avro',
            'arguments' => Avro::serialize([$input]), 'last_history_sequence' => count($events),
            'output' => $status === 'completed' ? Avro::serialize([$key => $number, 'processed' => true]) : null,
            'closed_at' => $closed ? $at($ms) : null,
        ]);
        $this->put('workflow_run_summaries', [
            'id' => $run, 'workflow_instance_id' => $instance, 'run_number' => 1, 'class' => $metadata['workflow_class'],
            'workflow_type' => $name, 'status' => $status, 'status_bucket' => $closed ? $status : 'running',
            'wait_reason' => $wait, 'wait_kind' => $kind, 'wait_deadline_at' => $deadline,
        ]);
    }
}
