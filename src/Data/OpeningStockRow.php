<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;

final readonly class OpeningStockRow
{
    /**
     * @param  Variant|int|string  $variant  Model, id, or SKU.
     * @param  Location|int|string  $location  Model, id, or full code (e.g. "WH1/A-01").
     * @param  Lot|LotData|int|string|null  $lot  Required for batch-tracked variants: model, id or code. A code or LotData that doesn't exist yet is created.
     * @param  array<StockUnit|StockUnitData|int|string>|null  $units  Required for serial-tracked variants, one per unit of quantity. New serial numbers are registered.
     */
    public function __construct(
        public Variant|int|string $variant,
        public Location|int|string $location,
        public string|int $quantity,
        public ?string $unitCost = null,
        public Lot|LotData|int|string|null $lot = null,
        public ?array $units = null,
    ) {}
}
