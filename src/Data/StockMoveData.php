<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;

/**
 * Input for ReceiveStock, IssueStock, ScrapStock (one location) and
 * TransferStock (location -> toLocation). Quantities are in base units.
 */
final readonly class StockMoveData
{
    /**
     * @param  string|null  $unitCost  Cost per base unit; ReceiveStock only. Defaults to the current average.
     * @param  Lot|LotData|int|string|null  $lot  Batch-tracked variants only: model, id or code. ReceiveStock creates a lot that doesn't exist yet; LotData gives it dates.
     * @param  array<StockUnit|StockUnitData|int|string>|null  $units  Serial-tracked variants only: one model, id or serial number (as a string) per unit moved. ReceiveStock registers serials that don't exist yet.
     */
    public function __construct(
        public Variant|int $variant,
        public Location|int $location,
        public string|int $quantity,
        public ?string $unitCost = null,
        public Location|int|null $toLocation = null,
        public PostingOptions $options = new PostingOptions,
        public Lot|LotData|int|string|null $lot = null,
        public ?array $units = null,
    ) {}
}
