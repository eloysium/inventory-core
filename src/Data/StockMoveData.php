<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Variant;

/**
 * Input for ReceiveStock, IssueStock, ScrapStock (one location) and
 * TransferStock (location -> toLocation). Quantities are in base units.
 */
final readonly class StockMoveData
{
    /** @param string|null $unitCost Cost per base unit; ReceiveStock only. Defaults to the current average. */
    public function __construct(
        public Variant|int $variant,
        public Location|int $location,
        public string|int $quantity,
        public ?string $unitCost = null,
        public Location|int|null $toLocation = null,
        public PostingOptions $options = new PostingOptions,
    ) {}
}
