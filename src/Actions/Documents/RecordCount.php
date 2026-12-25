<?php

namespace Eloysium\Inventory\Actions\Documents;

use Carbon\CarbonImmutable;
use Eloysium\Inventory\Actions\Stock\StockMover;
use Eloysium\Inventory\Contracts\CurrentUserResolver;
use Eloysium\Inventory\Data\CountEntryData;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockCountLine;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Support\Lots;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Resolve;
use Eloysium\Inventory\Support\StockUnits;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Support\Facades\DB;

/**
 * Records what was physically counted for a variant at a location in the
 * count's subtree: per lot for batch-tracked variants, per unit for
 * serial-tracked ones. Recording again replaces the earlier figure. A
 * variant, lot or unit not on the count (found stock) gets a new line; a new
 * lot or serial number has to be registered first.
 *
 * A unit is in one place: finding it somewhere returns a line that had it
 * elsewhere in this count to uncounted.
 */
final class RecordCount
{
    private const ATTEMPTS = 3;

    public function __construct(private readonly CurrentUserResolver $user) {}

    public function __invoke(StockCount $count, CountEntryData $entry): StockCountLine
    {
        StockCounts::assertEnabled();
        $variant = Resolve::variant($entry->variant);

        return DB::transaction(function () use ($count, $entry, $variant): StockCountLine {
            $locked = StockCounts::lock($count, StockCountStatus::Counting);

            // Holds the stock still while we note what the system has. The line's insert also
            // takes shared locks on the variant and the unit; postings lock them in that order.
            VariantLocks::acquire([$variant->id]);

            $location = $entry->location === null ? $locked->location : StockMover::internal($entry->location);

            if (! StockCounts::covers($locked, $location)) {
                throw InvalidLocation::notInSubtree($location->full_code, $locked->location->full_code);
            }

            $lot = Lots::for($variant, $entry->lot);
            $unit = StockUnits::for($variant, $entry->unit);
            $quantity = Quantity::of($entry->quantity)->assertPrecision($variant->product->baseUnit->precision);

            if ($quantity->isNegative()) {
                throw InvalidQuantity::notPositive((string) $quantity);
            }

            if ($unit !== null && ! $quantity->isZero() && ! $quantity->isEqualTo(1)) {
                throw InvalidStockUnit::oneUnitPerLine($unit->serial_number, (string) $quantity);
            }

            $countedAt = $entry->countedAt ? CarbonImmutable::instance($entry->countedAt) : CarbonImmutable::now();

            if ($countedAt->greaterThan(CarbonImmutable::now()->addMinute())) {
                throw InvalidMovement::inFuture();
            }

            // Locking reads here and below: a caller's transaction may have an older snapshot.
            if ($unit !== null) {
                $unit = Inventory::model('stock_unit', StockUnit::class)::query()->whereKey($unit->id)->sharedLock()->firstOrFail();
            }

            $userId = $this->user->id();
            $line = $locked->lines()->firstOrNew([
                'variant_id' => $variant->id,
                'location_id' => $location->id,
                'lot_key' => $lot === null ? 0 : $lot->id,
                'unit_key' => $unit === null ? 0 : $unit->id,
            ]);

            if ($line->exists) {
                // Against an old snapshot, saving the figure it already shows would write nothing.
                $line = Inventory::model('stock_count_line', StockCountLine::class)::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            }

            $line->lot_id ??= $lot?->id;
            $system = $unit === null
                ? StockCounts::onHand($line, locking: true)
                : StockCounts::unitQuantity($unit->location_id === $location->id);

            if (! $line->exists) {
                $line->stock_unit_id = $unit?->id;
                $line->expected_quantity = (string) $system;
            }

            $line->fill([
                'counted_quantity' => (string) $quantity,
                'counted_at' => $countedAt,
                'system_quantity' => (string) $system,
                'unit_movement_id' => $unit?->last_movement_id,
                'unit_location_id' => $unit?->location_id,
                'counted_by' => $userId === null ? null : (string) $userId,
                'reason' => $entry->reason,
            ])->save();

            if ($unit !== null && $quantity->isPositive()) {
                foreach (StockCounts::lines($locked, $unit->id) as $other) {
                    if ($other->id !== $line->id && Quantity::of($other->counted_quantity ?? 0)->isPositive()) {
                        $other->update([
                            'counted_quantity' => null,
                            'counted_at' => null,
                            'system_quantity' => null,
                            'unit_movement_id' => null,
                            'unit_location_id' => null,
                            'counted_by' => null,
                            'reason' => null,
                        ]);
                    }
                }
            }

            return $line;
        }, self::ATTEMPTS);
    }
}
