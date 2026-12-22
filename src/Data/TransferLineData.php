<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Variant;

final readonly class TransferLineData
{
    public function __construct(
        public Variant|int $variant,
        public string|int $quantity,
    ) {}
}
