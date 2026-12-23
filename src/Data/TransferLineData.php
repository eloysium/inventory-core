<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\Variant;

final readonly class TransferLineData
{
    /** @param  Lot|int|string|null  $lot  Batch-tracked variants only: model, id or code. */
    public function __construct(
        public Variant|int $variant,
        public string|int $quantity,
        public Lot|int|string|null $lot = null,
    ) {}
}
