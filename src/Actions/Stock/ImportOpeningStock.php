<?php

namespace Eloysium\Inventory\Actions\Stock;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Eloysium\Inventory\Actions\Catalog\CreateLot;
use Eloysium\Inventory\Actions\Catalog\RegisterStockUnits;
use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Data\OpeningStockRow;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Exceptions\InventoryException;
use Eloysium\Inventory\Exceptions\OpeningStockImportFailed;
use Eloysium\Inventory\Exceptions\SerialNotAtLocation;
use Eloysium\Inventory\Guards\StockCountFreezeGuard;
use Eloysium\Inventory\Inventory;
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
use Eloysium\Inventory\Support\Skus;
use Eloysium\Inventory\Support\StockUnits;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Support\Facades\DB;

/**
 * Loads starting balances: one `opening` batch from Inventory Adjustment into
 * each row's location, at the row's cost. Creates the lots and serials that
 * don't exist yet. All or nothing: every row is checked first and, if any is
 * invalid, nothing is created or posted and the exception lists the messages
 * per row key. Parsing files is the starter's job.
 * Importing the same rows twice adds the stock twice: run it once per
 * go-live, or pass an idempotency key.
 */
final class ImportOpeningStock
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly StockLedger $ledger,
        private readonly CreateLot $createLot,
        private readonly RegisterStockUnits $registerUnits,
    ) {}

    /** @param  iterable<int|string, OpeningStockRow>  $rows */
    public function __invoke(iterable $rows, PostingOptions $options = new PostingOptions): PostedBatch
    {
        $source = Location::system(LocationUsage::Adjustment);
        // By position: a generator may repeat its keys, or be read only once.
        $keys = [];
        $checked = [];
        $lines = [];
        $errors = [];
        $existing = $options->idempotencyKey === null ? null : $this->ledger->findByKey($options->idempotencyKey);

        foreach ($rows as $key => $row) {
            $keys[] = $key;
            $checked[] = $row;
            $i = count($keys) - 1;

            try {
                $lines[$i] = $this->line($row, $source, replaying: $existing !== null);
            } catch (InventoryException $e) {
                $errors[$i] = $e->getMessage();
            }
        }

        // A retry finds the lots and units its first attempt used, even if they were edited since.
        if ($existing !== null && $errors === []) {
            return $this->ledger->post(new MovementBatch(MovementType::Opening, $this->replayed($existing, $options, $lines, $checked), $options));
        }

        // Lots, units and stock succeed or fail together. This is the outermost transaction
        // (unless the caller has one), so it does the retrying.
        return DB::transaction(function () use ($lines, $checked, $keys, $errors, $options): PostedBatch {
            // Creating lots and units locks their variants; frozen counts come first (spec §5.1).
            StockCountFreezeGuard::lockFreezes(array_values(array_map(fn (PlannedMovement $line) => $line->to, $lines)));
            VariantLocks::acquire(array_map(fn (PlannedMovement $line) => $line->variant->id, $lines));

            $movements = [];
            $seen = [];
            $inStock = [];

            // Rows that describe their lot come first: others may name it by code alone, in any order.
            uksort($lines, fn (int $a, int $b) => [! $checked[$a]->lot instanceof LotData, $a] <=> [! $checked[$b]->lot instanceof LotData, $b]);

            foreach ($lines as $i => $line) {
                try {
                    $movements[$i] = $this->tracked($line, $checked[$i], $seen);
                    $inStock[$i] = $this->alreadyInStock($movements[$i]);
                } catch (InventoryException $e) {
                    $errors[$i] = $e->getMessage();
                }
            }

            $inStock = array_filter($inStock);

            // Units may be in stock because this very request was just posted by another process:
            // then the ledger replays it. Locking read: our snapshot may predate that batch.
            if ($inStock !== [] && ($options->idempotencyKey === null || $this->ledger->findByKey($options->idempotencyKey, locking: true) === null)) {
                $errors += $inStock;
            }

            if ($errors !== []) {
                ksort($errors);
                $byKey = [];

                foreach ($errors as $i => $message) {
                    $byKey[$keys[$i]][] = $message;
                }

                throw OpeningStockImportFailed::withErrors($byKey);
            }

            ksort($movements);

            return $this->ledger->post(new MovementBatch(MovementType::Opening, array_merge(...$movements), $options));
        }, self::ATTEMPTS);
    }

    /**
     * The row without its lot and units: checks everything that needs no new
     * records. A retry of a posted import also passes when the product or
     * location was archived since.
     */
    private function line(OpeningStockRow $row, Location $source, bool $replaying): PlannedMovement
    {
        $variant = $this->variant($row->variant, withArchived: $replaying);
        $location = StockMover::internal($this->location($row->location));
        $product = $variant->product;

        if (! $product->type->touchesLedger() || (! $replaying && (! $product->is_active || ! $variant->is_active))) {
            throw InvalidMovement::nonStockable($variant->sku);
        }

        if (! $replaying && (! $location->is_active || ! $location->is_stockable)) {
            throw InvalidMovement::locationNotAccepting($location->full_code);
        }

        Lots::required($variant, $row->lot);
        $hasUnits = StockUnits::required($variant, $row->units !== null && $row->units !== []);

        try {
            $unitCost = $row->unitCost === null ? null : BigDecimal::of($row->unitCost);
        } catch (MathException) {
            throw InvalidQuantity::notNumeric('unit cost '.$row->unitCost);
        }

        if ($unitCost !== null && $unitCost->isNegative()) {
            throw InvalidQuantity::notPositive((string) $unitCost);
        }

        $quantity = Quantity::of($row->quantity)->assertPositive()->assertPrecision($product->baseUnit->precision);

        if ($hasUnits && ! $quantity->isEqualTo(count($row->units ?? []))) {
            throw InvalidStockUnit::quantityMismatch($variant->sku, (string) $quantity, count($row->units ?? []));
        }

        return new PlannedMovement(variant: $variant, from: $source, to: $location, quantity: $quantity, unitCost: $unitCost);
    }

    /**
     * The movements of a row, creating its lot or units when they are new.
     *
     * @param  array<int, true>  $seen  Units of the rows so far, by id.
     * @return list<PlannedMovement>
     */
    private function tracked(PlannedMovement $line, OpeningStockRow $row, array &$seen): array
    {
        if ($row->lot !== null) {
            return [$this->with($line, lot: $this->createLot->firstOrCreate($line->variant, $row->lot))];
        }

        if ($row->units === null || $row->units === []) {
            return [$line];
        }

        $movements = [];

        foreach ($this->registerUnits->firstOrCreate($line->variant, $row->units) as $unit) {
            if (isset($seen[$unit->id])) {
                throw InvalidStockUnit::repeated($unit->serial_number);
            }

            $seen[$unit->id] = true;
            $movements[] = $this->with($line, unit: $unit);
        }

        return $movements;
    }

    /**
     * The ledger refuses these too, but can't say which row it was.
     *
     * @param  list<PlannedMovement>  $movements
     */
    private function alreadyInStock(array $movements): ?string
    {
        $ids = array_filter(array_map(fn (PlannedMovement $movement) => $movement->unit?->id, $movements));

        if ($ids === []) {
            return null;
        }

        // Read again: a unit passed as a model may have moved since it was loaded.
        $units = Inventory::model('stock_unit', StockUnit::class)::query()
            ->with('location')->whereKey($ids)->orderBy('id')->sharedLock()->get();

        foreach ($units as $unit) {
            if ($unit->location !== null && $unit->location->usage->isProjected()) {
                return SerialNotAtLocation::alreadyInStock($unit->serial_number, $movements[0]->variant->sku, $unit->location->full_code)->getMessage();
            }
        }

        return null;
    }

    /**
     * The lines of a repeated request, with the lots and units its first
     * attempt used: one movement per row, or per unit of a serial row.
     *
     * @param  array<int, PlannedMovement>  $lines
     * @param  array<int, OpeningStockRow>  $rows
     * @return list<PlannedMovement>
     */
    private function replayed(StockMovementBatch $existing, PostingOptions $options, array $lines, array $rows): array
    {
        $posted = $existing->movements()->with(['lot', 'stockUnit'])->orderBy('id')->get()->all();
        $movements = [];

        foreach ($lines as $i => $line) {
            foreach ($rows[$i]->units ?: [null] as $wanted) {
                $first = array_shift($posted);

                if (! StockUnits::same($wanted, $first?->stockUnit)) {
                    throw IdempotencyKeyConflict::forKey((string) $options->idempotencyKey);
                }

                $movements[] = $this->with($line, Lots::replayed($line->variant, $rows[$i]->lot, $first?->lot), $first?->stockUnit);
            }
        }

        return $movements;
    }

    private function with(PlannedMovement $line, ?Lot $lot = null, ?StockUnit $unit = null): PlannedMovement
    {
        return new PlannedMovement(
            variant: $line->variant,
            from: $line->from,
            to: $line->to,
            quantity: $unit === null ? $line->quantity : Quantity::of(1),
            unitCost: $line->unitCost,
            lot: $lot,
            unit: $unit,
        );
    }

    private function variant(Variant|int|string $variant, bool $withArchived): Variant
    {
        $model = Inventory::model('variant', Variant::class);
        $query = $withArchived ? $model::query()->withTrashed() : $model::query();

        $found = match (true) {
            $variant instanceof Variant => $variant,
            is_int($variant) => $query->find($variant),
            default => $query->where('sku', Skus::normalize($variant))->first(),
        };

        return $found ?? throw InvalidProduct::unknownVariant((string) (is_object($variant) ? $variant->getKey() : $variant));
    }

    private function location(Location|int|string $location): Location
    {
        $model = Inventory::model('location', Location::class);

        $found = match (true) {
            $location instanceof Location => $location,
            is_int($location) => $model::query()->find($location),
            default => $model::query()->where('full_code', strtoupper(trim($location)))->first(),
        };

        return $found ?? throw InvalidLocation::unknown((string) (is_object($location) ? $location->getKey() : $location));
    }
}
