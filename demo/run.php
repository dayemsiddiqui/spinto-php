<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Spinto\Demo\ReviewOrder;
use Spinto\Demo\StockCheckWorkflow;
use Workflow\V2\WorkflowStub;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$app = require __DIR__.'/bootstrap.php';
$console = $app->make(Kernel::class);
$console->bootstrap();

switch ($argv[1] ?? 'stock') {
    case 'stock':
        $workflow = WorkflowStub::make(StockCheckWorkflow::class);
        $workflow->start('SKU-1209');
        break;
    case 'review':
        $workflow = WorkflowStub::make(ReviewOrder::class);
        $workflow->start(['SKU-1209', 'SKU-3112']);
        break;
    case 'approve':
        $workflow = WorkflowStub::loadRun($argv[2] ?? '');
        if ($workflow->run()?->workflow_class !== ReviewOrder::class) {
            throw new RuntimeException('Expected a demo ReviewOrder run.');
        }
        $workflow->signal('approve');
        break;
    default:
        exit("Use stock, review or approve RUN_ID.\n");
}

$id = $workflow->currentRunId();
$console->call('queue:work', [
    '--stop-when-empty' => true, '--sleep' => 0, '--timeout' => 300, '--max-time' => 15, '--tries' => 1,
]);
echo $console->output();
$latest = WorkflowStub::loadRun($id);
echo 'Run '.$id.' is '.$latest->run()->status->value.PHP_EOL;
if ($latest->run()->status->value === 'waiting') {
    echo 'To approve this demo order, run php demo/run.php approve '.$id.PHP_EOL;
} else {
    echo json_encode($latest->output(), JSON_PRETTY_PRINT).PHP_EOL;
}
