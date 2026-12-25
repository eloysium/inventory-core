<?php

namespace Eloysium\Inventory\Reports\Rows;

final readonly class CountVarianceRow
{
    /** @param  string|null  $serialLocation  Where the system had the serial when it was counted; it was misplaced if this differs from $location. */
    public function __construct(
        public int $lineId,
        public int $variantId,
        public string $sku,
        public string $name,
        public int $locationId,
        public string $location,
        public string $unit,
        public string $expected,
        public ?string $counted,
        public ?string $system,
        public ?string $difference,
        public ?string $differenceCost,
        public ?string $reason,
        public ?string $lot = null,
        public ?string $serial = null,
        public ?string $serialLocation = null,
    ) {}
}
