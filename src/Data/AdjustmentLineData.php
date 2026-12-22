<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Variant;

final readonly class AdjustmentLineData
{
    /**
     * @param  string|int  $quantityDelta  Signed base-unit change: positive adds stock, negative removes it.
     * @param  string|null  $unitCost  Cost per base unit for additions; defaults to the current average cost.
     */
    public function __construct(
        public Variant|int $variant,
        public string|int $quantityDelta,
        public ?string $unitCost = null,
    ) {}
}
