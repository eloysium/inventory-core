<?php

namespace Eloysium\Inventory\Actions\Stock;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Actions\Catalog\CreateLot;
use Eloysium\Inventory\Actions\Catalog\RegisterStockUnits;
use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Data\StockMoveData;
use Eloysium\Inventory\Data\StockUnitData;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Exceptions\InvalidLot;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Guards\StockCountFreezeGuard;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\PostedBatch;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Lots;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Resolve;
use Eloysium\Inventory\Support\StockUnits;
use Illuminate\Support\Facades\DB;

/**
 * Shared posting used by the ad-hoc stock Actions: one line, or one per unit
 * for serial-tracked variants.
 */
final class StockMover
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly StockLedger $ledger,
        private readonly CreateLot $createLot,
        private readonly RegisterStockUnits $registerUnits,
    ) {}

    public function post(MovementType $type, StockMoveData $data, Location $from, Location $to): PostedBatch
    {
        $variant = Resolve::variant($data->variant);
        $key = $data->options->idempotencyKey;

        // A retry finds the lot and units its first attempt used, even if they were edited since.
        if ($key !== null && ($existing = $this->ledger->findByKey($key))) {
            $lot = Lots::replayed($variant, $data->lot, $existing->movements()->with('lot')->orderBy('id')->first()?->lot);

            return $this->ledger->post($this->batch($type, $data, $variant, $from, $to, $lot, $this->replayedUnits($existing, $key, $data)));
        }

        $new = $type === MovementType::Receipt ? $this->newLot($variant, $data->lot) : null;
        $newUnits = $type === MovementType::Receipt && $this->hasNewUnits($variant, $data->units);

        if ($new === null && ! $newUnits) {
            return $this->ledger->post($this->batch($type, $data, $variant, $from, $to, Lots::for($variant, $data->lot), StockUnits::all($variant, $data->units)));
        }

        // Lot or units and receipt succeed or fail together. This is now the outermost
        // transaction (unless the caller has one), so it does the retrying.
        return DB::transaction(function () use ($type, $data, $variant, $from, $to, $new, $newUnits): PostedBatch {
            // Creating the lot or units locks the variant; frozen counts come first (spec §5.1).
            StockCountFreezeGuard::lockFreezes([$from, $to]);

            $lot = $new === null ? null : $this->firstOrCreate($variant, $new);
            $units = $newUnits ? $this->registerUnits->firstOrCreate($variant, $data->units ?? []) : [];

            return $this->ledger->post($this->batch($type, $data, $variant, $from, $to, $lot, $units));
        }, self::ATTEMPTS);
    }

    /** What to create, when a receipt names a lot the variant doesn't have yet. */
    private function newLot(Variant $variant, Lot|LotData|int|string|null $lot): ?LotData
    {
        if (! Lots::required($variant, $lot) || $lot instanceof Lot || is_int($lot) || Lots::find($variant, $lot) !== null) {
            return null;
        }

        return $lot instanceof LotData ? $lot : new LotData($lot);
    }

    private function firstOrCreate(Variant $variant, LotData $data): Lot
    {
        try {
            return ($this->createLot)($variant, $data);
        } catch (InvalidLot $e) {
            // Another receipt created it first. Locking read: our snapshot may predate it.
            return Lots::find($variant, $data, locking: true) ?? throw $e;
        }
    }

    /**
     * Whether a receipt names serials the variant doesn't have yet.
     *
     * @param  array<StockUnit|StockUnitData|int|string>|null  $units
     */
    private function hasNewUnits(Variant $variant, ?array $units): bool
    {
        if ($units === null || ! StockUnits::required($variant, $units !== [])) {
            return false;
        }

        foreach (StockUnits::locate($variant, $units) as $unit) {
            if ($unit instanceof StockUnitData) {
                return true;
            }
        }

        return false;
    }

    /**
     * The units the first attempt moved, when this request lists the same ones.
     *
     * @return list<StockUnit>
     */
    private function replayedUnits(StockMovementBatch $existing, string $key, StockMoveData $data): array
    {
        $used = [];

        foreach ($existing->movements()->with('stockUnit')->orderBy('id')->get() as $movement) {
            if ($movement->stockUnit !== null) {
                $used[] = $movement->stockUnit;
            }
        }

        $units = array_values($data->units ?? []);

        foreach ($units as $i => $unit) {
            if (! StockUnits::same($unit, $used[$i] ?? null)) {
                throw IdempotencyKeyConflict::forKey($key);
            }
        }

        return array_slice($used, 0, count($units));
    }

    /** @param  list<StockUnit>  $units */
    private function batch(MovementType $type, StockMoveData $data, Variant $variant, Location $from, Location $to, ?Lot $lot, array $units): MovementBatch
    {
        $quantity = Quantity::of($data->quantity);

        if ($units !== [] && ! $quantity->isEqualTo(count($units))) {
            throw InvalidStockUnit::quantityMismatch($variant->sku, (string) $quantity, count($units));
        }

        $line = fn (Quantity $quantity, ?StockUnit $unit = null) => new PlannedMovement(
            variant: $variant,
            from: $from,
            to: $to,
            quantity: $quantity,
            unitCost: $data->unitCost === null ? null : BigDecimal::of($data->unitCost),
            lot: $lot,
            unit: $unit,
        );

        $lines = $units === []
            ? [$line($quantity)]
            : array_map(fn (StockUnit $unit) => $line(Quantity::of(1), $unit), $units);

        return new MovementBatch($type, $lines, $data->options);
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
