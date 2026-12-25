<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Actions\Stock\StockMover;
use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Data\TransferData;
use Eloysium\Inventory\Enums\TransferStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockTransfer;
use Eloysium\Inventory\Support\Lots;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Resolve;
use Eloysium\Inventory\Support\StockUnits;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Support\Facades\DB;

/** Creates a draft transfer between two physical locations. */
final class CreateTransfer
{
    public function __construct(private readonly NumberGenerator $numbers) {}

    public function __invoke(TransferData $data): StockTransfer
    {
        if ($data->lines === []) {
            throw DocumentStateInvalid::empty('transfer');
        }

        $from = StockMover::internal($data->from);
        $to = StockMover::internal($data->to);

        if ($from->id === $to->id) {
            throw InvalidMovement::sameLocation();
        }

        return DB::transaction(function () use ($data, $from, $to): StockTransfer {
            $model = Inventory::model('stock_transfer', StockTransfer::class);
            $transfer = new $model([
                'number' => $this->numbers->next('transfer'),
                'from_location_id' => $from->id,
                'to_location_id' => $to->id,
                'status' => TransferStatus::Draft,
                'reason' => $data->reason,
                'notes' => $data->notes,
            ]);
            $transfer->setCustomFields($data->customFields);
            $transfer->save();

            VariantLocks::acquire(array_map(fn ($line) => Resolve::variant($line->variant)->id, $data->lines));

            foreach ($data->lines as $line) {
                $variant = Resolve::variant($line->variant);
                $quantity = Quantity::of($line->quantity)->assertPositive()->assertPrecision($variant->product->baseUnit->precision);

                $unit = StockUnits::for($variant, $line->unit);

                if ($unit !== null && ! $quantity->isEqualTo(1)) {
                    throw InvalidStockUnit::oneUnitPerLine($unit->serial_number, (string) $quantity);
                }

                $transfer->lines()->create([
                    'variant_id' => $variant->id,
                    'lot_id' => Lots::for($variant, $line->lot)?->id,
                    'stock_unit_id' => $unit?->id,
                    'quantity' => (string) $quantity,
                ]);
            }

            return $transfer;
        });
    }
}
