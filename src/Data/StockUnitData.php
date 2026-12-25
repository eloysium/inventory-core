<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Lot;

final readonly class StockUnitData
{
    /**
     * @param  string  $serialNumber  Unique per variant.
     * @param  Lot|int|string|null  $lot  Model, id or code of an existing lot. Informational: movements of the unit carry no lot.
     * @param  array<string, mixed>  $customFields
     */
    public function __construct(
        public string $serialNumber,
        public Lot|int|string|null $lot = null,
        public array $customFields = [],
    ) {}
}
