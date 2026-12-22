<?php

namespace Eloysium\Inventory\Reports\Rows;

final readonly class InTransitTotals
{
    public function __construct(
        public int $transfers,
        public int $lines,
        public string $outstandingValue,
    ) {}
}
