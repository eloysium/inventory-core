<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Location;

final readonly class AdjustmentData
{
    /**
     * @param  list<AdjustmentLineData>  $lines
     * @param  array<string, mixed>  $customFields
     */
    public function __construct(
        public Location|int $location,
        public array $lines,
        public ?string $reason = null,
        public ?string $notes = null,
        public array $customFields = [],
    ) {}
}
