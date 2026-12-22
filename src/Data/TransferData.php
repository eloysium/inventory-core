<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Location;

final readonly class TransferData
{
    /**
     * @param  list<TransferLineData>  $lines
     * @param  array<string, mixed>  $customFields
     */
    public function __construct(
        public Location|int $from,
        public Location|int $to,
        public array $lines,
        public ?string $reason = null,
        public ?string $notes = null,
        public array $customFields = [],
    ) {}
}
