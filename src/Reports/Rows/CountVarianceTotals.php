<?php

namespace Eloysium\Inventory\Reports\Rows;

final readonly class CountVarianceTotals
{
    /** @param  string|null  $accuracy  Percent of counted lines with no difference, 2 decimals; null before posting. */
    public function __construct(
        public int $lines,
        public int $counted,
        public int $matched,
        public ?string $accuracy,
        public string $gainsCost,
        public string $lossesCost,
        public string $netCost,
    ) {}
}
