<?php

namespace Eloysium\Inventory\Data;

use DateTimeInterface;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Variant;

final readonly class CountEntryData
{
    /**
     * @param  Location|int|null  $location  Where it was counted; defaults to the count's root location.
     * @param  DateTimeInterface|null  $countedAt  When it was counted; defaults to now.
     */
    public function __construct(
        public Variant|int $variant,
        public string|int $quantity,
        public Location|int|null $location = null,
        public ?DateTimeInterface $countedAt = null,
        public ?string $reason = null,
    ) {}
}
