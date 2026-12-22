<?php

namespace Eloysium\Inventory\Actions\Stock;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Data\StockMoveData;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\PostedBatch;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Resolve;

/**
 * Shared single-line posting used by the ad-hoc stock Actions.
 */
final class StockMover
{
    public function __construct(private readonly StockLedger $ledger) {}

    public function post(MovementType $type, StockMoveData $data, Location $from, Location $to): PostedBatch
    {
        return $this->ledger->post(new MovementBatch($type, [
            new PlannedMovement(
                variant: Resolve::variant($data->variant),
                from: $from,
                to: $to,
                quantity: Quantity::of($data->quantity),
                unitCost: $data->unitCost === null ? null : BigDecimal::of($data->unitCost),
            ),
        ], $data->options));
    }

    public static function internal(Location|int $location): Location
    {
        $location = Resolve::location($location);

        if ($location->usage !== LocationUsage::Internal) {
            throw InvalidMovement::wrongLocationUsage($location->full_code, 'physical (internal)');
        }

        return $location;
    }
}
