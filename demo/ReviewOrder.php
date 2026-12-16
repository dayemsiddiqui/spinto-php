<?php

namespace Spinto\Demo;

use Workflow\V2\Attributes\Signal;
use Workflow\V2\Workflow;

#[Signal('approve')]
final class ReviewOrder extends Workflow
{
    public function handle(array $skus): array
    {
        $stock = self::all(array_map(
            fn (string $sku) => fn () => self::activity(CheckInventory::class, $sku),
            $skus,
        ));
        self::await('approve');

        return ['approved' => true, 'stock' => $stock];
    }
}
