<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;

final readonly class TransferLineData
{
    /**
     * @param  Lot|int|string|null  $lot  Batch-tracked variants only: model, id or code.
     * @param  StockUnit|int|string|null  $unit  Serial-tracked variants only: model, id or serial number (as a string). The quantity is then 1.
     */
    public function __construct(
        public Variant|int $variant,
        public string|int $quantity,
        public Lot|int|string|null $lot = null,
        public StockUnit|int|string|null $unit = null,
    ) {}
}
