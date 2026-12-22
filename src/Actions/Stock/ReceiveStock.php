<?php

namespace Eloysium\Inventory\Actions\Stock;

use Eloysium\Inventory\Data\StockMoveData;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Ledger\PostedBatch;
use Eloysium\Inventory\Models\Location;

/**
 * Supplier → location, at the given unit cost.
 */
final class ReceiveStock
{
    public function __construct(private readonly StockMover $mover) {}

    public function __invoke(StockMoveData $data): PostedBatch
    {
        return $this->mover->post(MovementType::Receipt, $data, Location::system(LocationUsage::Supplier), StockMover::internal($data->location));
    }
}
