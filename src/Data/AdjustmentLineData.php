<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\Variant;

final readonly class AdjustmentLineData
{
    /**
     * @param  string|int  $quantityDelta  Signed base-unit change: positive adds stock, negative removes it.
     * @param  string|null  $unitCost  Cost per base unit for additions; defaults to the current average cost.
     * @param  Lot|int|string|null  $lot  Batch-tracked variants only: model, id or code of an existing lot.
     */
    public function __construct(
        public Variant|int $variant,
        public string|int $quantityDelta,
        public ?string $unitCost = null,
        public Lot|int|string|null $lot = null,
    ) {}
}
