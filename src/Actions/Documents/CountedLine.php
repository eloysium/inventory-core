<?php

namespace Eloysium\Inventory\Actions\Documents;

use Carbon\CarbonImmutable;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockCountLine;
use Eloysium\Inventory\Support\Quantity;

/**
 * How one line of a count compares with the system, and the movement that
 * settles it: none when $from and $to are null.
 *
 * @internal
 */
final readonly class CountedLine
{
    public Quantity $difference;

    public function __construct(
        public StockCountLine $line,
        public Quantity $counted,
        public CarbonImmutable $countedAt,
        public Quantity $system,
        public ?Location $from = null,
        public ?Location $to = null,
        public ?int $unitMovementId = null,
        public ?int $unitLocationId = null,
    ) {
        $this->difference = $counted->minus($system);
    }
}
