<?php

namespace Eloysium\Inventory\Data;

use DateTimeInterface;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;

final readonly class CountEntryData
{
    /**
     * @param  string|int  $quantity  What was found. For a serial unit: 1 when it is there, 0 when it is missing.
     * @param  Location|int|null  $location  Where it was counted; defaults to the count's root location.
     * @param  DateTimeInterface|null  $countedAt  When it was counted; defaults to now.
     * @param  Lot|int|string|null  $lot  Model, id or code of an existing lot; required for batch-tracked variants.
     * @param  StockUnit|int|string|null  $unit  Model, id or serial number of a registered unit; required for serial-tracked variants.
     */
    public function __construct(
        public Variant|int $variant,
        public string|int $quantity,
        public Location|int|null $location = null,
        public ?DateTimeInterface $countedAt = null,
        public ?string $reason = null,
        public Lot|int|string|null $lot = null,
        public StockUnit|int|string|null $unit = null,
    ) {}
}
