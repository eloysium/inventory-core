<?php

namespace Eloysium\Inventory\Actions\Stock;

use Eloysium\Inventory\Data\StockMoveData;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Ledger\PostedBatch;
use Eloysium\Inventory\Models\Location;

/**
 * Location → Scrap. Pass a reason in the options.
 */
final class ScrapStock
{
    public function __construct(private readonly StockMover $mover) {}

    public function __invoke(StockMoveData $data): PostedBatch
    {
        return $this->mover->post(MovementType::Scrap, $data, StockMover::internal($data->location), Location::system(LocationUsage::Scrap));
    }
}
