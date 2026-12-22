<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Variant;

final readonly class OpeningStockRow
{
    /**
     * @param  Variant|int|string  $variant  Model, id, or SKU.
     * @param  Location|int|string  $location  Model, id, or full code (e.g. "WH1/A-01").
     */
    public function __construct(
        public Variant|int|string $variant,
        public Location|int|string $location,
        public string|int $quantity,
        public ?string $unitCost = null,
    ) {}
}
