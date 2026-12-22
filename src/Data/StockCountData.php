<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Variant;

final readonly class StockCountData
{
    /**
     * @param  Location|int  $location  Root of the counted subtree (a physical location).
     * @param  list<Variant|int>|null  $variants  Limit the count to these variants (a cycle count); null counts everything in stock.
     * @param  bool  $freezeLocation  Block movements in the subtree while counting.
     * @param  array<string, mixed>  $customFields
     */
    public function __construct(
        public Location|int $location,
        public ?array $variants = null,
        public bool $freezeLocation = false,
        public ?string $reason = null,
        public ?string $notes = null,
        public array $customFields = [],
    ) {}
}
