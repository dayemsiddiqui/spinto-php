<?php

namespace Spinto\Demo;

use Workflow\V2\Activity;

final class CheckInventory extends Activity
{
    public function handle(string $sku): array
    {
        return ['sku' => $sku, 'available' => 24];
    }
}
