<?php

namespace Eloysium\Inventory\Actions\Stock;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Eloysium\Inventory\Data\OpeningStockRow;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Exceptions\InventoryException;
use Eloysium\Inventory\Exceptions\OpeningStockImportFailed;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\PostedBatch;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Skus;

/**
 * Loads starting balances: one `opening` batch from Inventory Adjustment into
 * each row's location, at the row's cost. All or nothing: every row is
 * checked first and, if any is invalid, nothing is posted and the exception
 * lists the messages per row key. Parsing files is the starter's job.
 * Importing the same rows twice adds the stock twice: run it once per
 * go-live, or pass an idempotency key.
 */
final class ImportOpeningStock
{
    public function __construct(private readonly StockLedger $ledger) {}

    /** @param  iterable<int|string, OpeningStockRow>  $rows */
    public function __invoke(iterable $rows, PostingOptions $options = new PostingOptions): PostedBatch
    {
        $source = Location::system(LocationUsage::Adjustment);
        $lines = [];
        $errors = [];

        foreach ($rows as $key => $row) {
            try {
                $lines[] = $this->line($row, $source);
            } catch (InventoryException $e) {
                $errors[$key][] = $e->getMessage();
            }
        }

        if ($errors !== []) {
            throw OpeningStockImportFailed::withErrors($errors);
        }

        return $this->ledger->post(new MovementBatch(MovementType::Opening, $lines, $options));
    }

    private function line(OpeningStockRow $row, Location $source): PlannedMovement
    {
        $variant = $this->variant($row->variant);
        $location = StockMover::internal($this->location($row->location));
        $product = $variant->product;

        if (! $product->type->touchesLedger() || ! $product->is_active || ! $variant->is_active) {
            throw InvalidMovement::nonStockable($variant->sku);
        }

        match ($product->tracking_type) {
            TrackingType::Quantity => null,
            TrackingType::Batch => throw InvalidMovement::lotRequired($variant->sku),
            TrackingType::Serial => throw InvalidMovement::serialRequired($variant->sku),
        };

        try {
            $unitCost = $row->unitCost === null ? null : BigDecimal::of($row->unitCost);
        } catch (MathException) {
            throw InvalidQuantity::notNumeric('unit cost '.$row->unitCost);
        }

        if ($unitCost !== null && $unitCost->isNegative()) {
            throw InvalidQuantity::notPositive((string) $unitCost);
        }

        return new PlannedMovement(
            variant: $variant,
            from: $source,
            to: $location,
            quantity: Quantity::of($row->quantity)->assertPositive()->assertPrecision($product->baseUnit->precision),
            unitCost: $unitCost,
        );
    }

    private function variant(Variant|int|string $variant): Variant
    {
        $model = Inventory::model('variant', Variant::class);

        $found = match (true) {
            $variant instanceof Variant => $variant,
            is_int($variant) => $model::query()->find($variant),
            default => $model::query()->where('sku', Skus::normalize($variant))->first(),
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
