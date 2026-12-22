<?php

namespace Eloysium\Inventory\Data;

final readonly class ProductUnitData
{
    /**
     * @param  int|string  $unit  Unit id or code.
     * @param  string  $factor  Base units in one of this unit, e.g. "12" for a box of 12.
     */
    public function __construct(
        public int|string $unit,
        public string $factor,
        public bool $isPurchaseDefault = false,
        public bool $isSalesDefault = false,
    ) {}
}
