<?php

namespace Eloysium\Inventory\Ledger;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\StockUnitStatus;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Exceptions\SerialNotAtLocation;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockUnit;

/**
 * The serial units of one posting: locks them, checks each line against where
 * its unit is at that point (invariant §5.3 #5), and moves them. A unit moved
 * twice in one batch is checked against its new place the second time.
 *
 * @internal
 */
final class UnitTracker
{
    /** @param  array<int, StockUnit>  $units  Locked rows by id. */
    private function __construct(private readonly array $units, private readonly ?int $reversesBatchId = null) {}

    /** Locks the batch's units, ascending id: last in the lock order (spec §5.1). */
    public static function lock(MovementBatch $batch): self
    {
        $ids = [];

        foreach ($batch->lines as $line) {
            if ($line->unit !== null) {
                $ids[$line->unit->id] = true;
            }
        }

        if ($ids === []) {
            return new self([]);
        }

        $ids = array_keys($ids);
        sort($ids);

        return new self(Inventory::model('stock_unit', StockUnit::class)::query()
            ->with('location')->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all(), $batch->reversesBatchId);
    }

    /**
     * Checks a line against its unit and fixes its cost: a unit keeps the
     * cost it was received at, under every costing method (spec §6).
     */
    public function prepare(PlannedMovement $line): PlannedMovement
    {
        if ($line->unit === null) {
            return $line;
        }

        $unit = $this->unit($line);
        $this->assertCanMove($unit, $line);

        if ($line->reversesId !== null) {
            $this->assertNotMovedSince($unit, $line->reversesId);
        }

        $known = $unit->unit_cost === null ? null : BigDecimal::of($unit->unit_cost);

        if ($line->presetTotalCost !== null) {
            return $line;
        }

        // Quantity is 1, so the unit cost is the total. Null leaves it to the costing method.
        $cost = $line->isIncoming() ? $line->unitCost ?? $known : $known;

        return $cost === null ? $line : $line->withTotalCost($cost);
    }

    /** Call after costing the line. */
    public function move(PlannedMovement $line, BigDecimal $total): void
    {
        if ($line->unit === null) {
            return;
        }

        $unit = $this->unit($line);
        $unit->follow($line->to, (string) $total, $line->reversesId !== null);
        $unit->setRelation('location', $unit->location_id === null ? null : $line->to);
    }

    /** Call once the line's movement exists. */
    public function moved(PlannedMovement $line, int $movementId): void
    {
        if ($line->unit !== null) {
            $this->unit($line)->last_movement_id = $movementId;
        }
    }

    public function save(): void
    {
        foreach ($this->units as $unit) {
            $unit->save();
        }
    }

    private function unit(PlannedMovement $line): StockUnit
    {
        $id = (int) $line->unit?->id;

        return $this->units[$id] ?? throw InvalidStockUnit::unknown('#'.$id, $line->variant->sku);
    }

    private function assertCanMove(StockUnit $unit, PlannedMovement $line): void
    {
        $sku = $line->variant->sku;
        $at = $unit->location;

        if ($unit->status === StockUnitStatus::Reserved
            && ($line->from->usage !== LocationUsage::Internal || $line->to->usage !== LocationUsage::Internal)) {
            throw InvalidStockUnit::reserved($unit->serial_number);
        }

        // Places are compared by the locked row's location_id. The location model is a plain read:
        // under REPEATABLE READ it is missing when the location is newer than our snapshot.
        if ($unit->location_id === $line->from->id) {
            return;
        }

        if ($line->from->usage->isProjected()) {
            throw SerialNotAtLocation::at($unit->serial_number, $sku, $line->from->full_code, $unit->location_id === null ? null : $at->full_code ?? '#'.$unit->location_id);
        }

        if ($unit->location_id === null) {
            return; // never received, or its receipt was reversed
        }

        // Virtual locations exist from installation, so one we can't see is a new physical one.
        if ($at === null || $at->usage->isProjected()) {
            throw SerialNotAtLocation::alreadyInStock($unit->serial_number, $sku, $at->full_code ?? '#'.$unit->location_id);
        }

        // A sold or scrapped unit can be received or found again. A reversal can't bring it
        // back from where it no longer is: undoing an old write-off would restock a unit sold since.
        $canComeFromAnywhere = $line->reversesId === null
            && in_array($line->from->usage, [LocationUsage::Supplier, LocationUsage::Adjustment], true);

        if (! $canComeFromAnywhere) {
            throw SerialNotAtLocation::at($unit->serial_number, $sku, $line->from->full_code, $at->full_code);
        }
    }

    /**
     * A unit's movements are undone newest first: a reversal is refused while
     * anything the unit did afterwards still stands. Undoing the first of two
     * sales would restock a unit the second customer has, and undoing an older
     * receipt could take the unit out at a cost it no longer has. Later movements that were reversed themselves don't count,
     * nor do later lines of the batch being reversed, which are undone first.
     */
    private function assertNotMovedSince(StockUnit $unit, int $movementId): void
    {
        if ($unit->last_movement_id === $movementId) {
            return;
        }

        // Locking read: our snapshot may be older than the unit's last movement. Not ordered by id:
        // MySQL would then scan the primary key and lock the end of the ledger. The reversals
        // are matched in PHP, because a subquery would not be a locking read on MySQL.
        $later = Inventory::model('stock_movement', StockMovement::class)::query()
            ->where('stock_unit_id', $unit->id)->where('id', '>', $movementId)
            ->sharedLock()->get(['id', 'batch_id', 'reverses_id']);
        $reversed = $later->pluck('reverses_id')->filter()->all();

        foreach ($later as $movement) {
            if ($movement->reverses_id === null && $movement->batch_id !== $this->reversesBatchId && ! in_array($movement->id, $reversed, true)) {
                throw InvalidStockUnit::movedSince($unit->serial_number);
            }
        }
    }
}
