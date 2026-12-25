<?php

namespace Eloysium\Inventory\Actions\Documents;

use Carbon\CarbonImmutable;
use Eloysium\Inventory\Actions\Stock\StockMover;
use Eloysium\Inventory\Contracts\CurrentUserResolver;
use Eloysium\Inventory\Data\CountEntryData;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockCountLine;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Resolve;
use Illuminate\Support\Facades\DB;

/**
 * Records what was physically counted for a variant at a location in the
 * count's subtree. Recording again replaces the earlier figure. A variant
 * not on the count (found stock) gets a new line.
 */
final class RecordCount
{
    public function __construct(private readonly CurrentUserResolver $user) {}

    public function __invoke(StockCount $count, CountEntryData $entry): StockCountLine
    {
        StockCounts::assertEnabled();

        return DB::transaction(function () use ($count, $entry): StockCountLine {
            $locked = StockCounts::lock($count, StockCountStatus::Counting);
            $variant = Resolve::variant($entry->variant);

            // Counted per unit, which arrives with M4 step 4: a quantity could never be posted.
            if ($variant->product->tracking_type === TrackingType::Serial) {
                throw InvalidMovement::serialRequired($variant->sku);
            }

            $location = $entry->location === null ? $locked->location : StockMover::internal($entry->location);

            if ($location->id !== $locked->location_id && ! $location->isDescendantOf($locked->location)) {
                throw InvalidLocation::notInSubtree($location->full_code, $locked->location->full_code);
            }

            $quantity = Quantity::of($entry->quantity)->assertPrecision($variant->product->baseUnit->precision);

            if ($quantity->isNegative()) {
                throw InvalidQuantity::notPositive((string) $quantity);
            }

            $countedAt = $entry->countedAt ? CarbonImmutable::instance($entry->countedAt) : CarbonImmutable::now();

            if ($countedAt->greaterThan(CarbonImmutable::now()->addMinute())) {
                throw InvalidMovement::inFuture();
            }

            $userId = $this->user->id();
            $line = $locked->lines()->firstOrNew(['variant_id' => $variant->id, 'location_id' => $location->id]);

            if (! $line->exists) {
                $line->expected_quantity = (string) StockCounts::onHand($variant->id, $location->id);
            }

            $line->fill([
                'counted_quantity' => (string) $quantity,
                'counted_at' => $countedAt,
                'as_of_movement_id' => StockCounts::movementMark(),
                'counted_by' => $userId === null ? null : (string) $userId,
                'reason' => $entry->reason,
            ])->save();

            return $line;
        });
    }
}
