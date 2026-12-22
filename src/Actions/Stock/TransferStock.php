<?php

namespace Eloysium\Inventory\Actions\Stock;

use Eloysium\Inventory\Data\StockMoveData;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Ledger\PostedBatch;
use Eloysium\Inventory\Models\Location;

/**
 * Immediate move between two physical locations.
 */
final class TransferStock
{
    public function __construct(private readonly StockMover $mover) {}

    public function __invoke(StockMoveData $data): PostedBatch
    {
        return $this->mover->post(MovementType::Transfer, $data, StockMover::internal($data->location), StockMover::internal($data->toLocation ?? throw InvalidMovement::sameLocation()));
    }
}
