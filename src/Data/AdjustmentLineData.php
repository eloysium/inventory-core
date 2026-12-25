<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;

final readonly class AdjustmentLineData
{
    /**
     * @param  string|int  $quantityDelta  Signed base-unit change: positive adds stock, negative removes it.
     * @param  string|null  $unitCost  Cost per base unit for additions; defaults to the current average cost.
     * @param  Lot|int|string|null  $lot  Batch-tracked variants only: model, id or code of an existing lot.
     * @param  StockUnit|int|string|null  $unit  Serial-tracked variants only: model, id or serial number (as a string) of a registered unit. The change is then 1 or -1.
     */
    public function __construct(
        public Variant|int $variant,
        public string|int $quantityDelta,
        public ?string $unitCost = null,
        public Lot|int|string|null $lot = null,
        public StockUnit|int|string|null $unit = null,
    ) {}
}
