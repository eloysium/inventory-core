<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\LocationUsage;

final readonly class LocationData
{
    /** @param array<string, mixed> $customFields */
    public function __construct(
        public string $code,
        public string $name,
        public LocationType $type,
        public ?int $parentId = null,
        public LocationUsage $usage = LocationUsage::Internal,
        public bool $isStockable = true,
        public array $customFields = [],
    ) {}
}
