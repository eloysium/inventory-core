<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Actions\Stock\StockMover;
use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Data\AdjustmentData;
use Eloysium\Inventory\Enums\DocumentStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockAdjustment;
use Eloysium\Inventory\Support\Lots;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Resolve;
use Eloysium\Inventory\Support\StockUnits;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Support\Facades\DB;

final class CreateAdjustment
{
    public function __construct(private readonly NumberGenerator $numbers) {}

    public function __invoke(AdjustmentData $data): StockAdjustment
    {
        if ($data->lines === []) {
            throw DocumentStateInvalid::empty('adjustment');
        }

        $location = StockMover::internal($data->location);

        return DB::transaction(function () use ($data, $location): StockAdjustment {
            $model = Inventory::model('stock_adjustment', StockAdjustment::class);
            $adjustment = new $model([
                'number' => $this->numbers->next('adjustment'),
                'location_id' => $location->id,
                'reason' => $data->reason,
                'notes' => $data->notes,
                'status' => DocumentStatus::Draft,
            ]);
            $adjustment->setCustomFields($data->customFields);
            $adjustment->save();

            VariantLocks::acquire(array_map(fn ($line) => Resolve::variant($line->variant)->id, $data->lines));

            foreach ($data->lines as $line) {
                $variant = Resolve::variant($line->variant);
                $delta = Quantity::of($line->quantityDelta)->assertPrecision($variant->product->baseUnit->precision);

                if ($delta->isZero()) {
                    throw InvalidQuantity::notPositive('0');
                }

                $unit = StockUnits::for($variant, $line->unit);

                if ($unit !== null && ! $delta->isEqualTo(1) && ! $delta->isEqualTo(-1)) {
                    throw InvalidStockUnit::oneUnitPerLine($unit->serial_number, (string) $delta);
                }

                $adjustment->lines()->create([
                    'variant_id' => $variant->id,
                    'lot_id' => Lots::for($variant, $line->lot)?->id,
                    'stock_unit_id' => $unit?->id,
                    'quantity_delta' => (string) $delta,
                    'unit_cost' => $line->unitCost === null ? null : (string) Quantity::of($line->unitCost),
                ]);
            }

            return $adjustment;
        });
    }
}
