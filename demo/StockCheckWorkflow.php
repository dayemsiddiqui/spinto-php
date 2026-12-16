<?php

namespace Spinto\Demo;

use Workflow\V2\Workflow;

use function Workflow\V2\activity;

final class StockCheckWorkflow extends Workflow
{
    public function handle(string $sku): array
    {
        return activity(CheckInventory::class, $sku);
    }
}
