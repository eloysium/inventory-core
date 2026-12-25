<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Data\StockUnitData;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Lots;
use Eloysium\Inventory\Support\StockUnits;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates serial units of a serial-tracked variant, without stock: all or
 * none. To bring new units in, use ReceiveStock, which registers them too.
 *
 * It locks the variant: a caller that also posts stock in the same
 * transaction should first call StockCountFreezeGuard::lockFreezes() for the
 * locations (spec §5.1).
 */
final class RegisterStockUnits
{
    /**
     * @param  array<StockUnitData|string>  $units  Serial numbers, or data with a lot and custom fields.
     * @return list<StockUnit>
     */
    public function __invoke(Variant $variant, array $units): array
    {
        return $this->register($variant, $units, reuse: false);
    }

    /**
     * The units of a receipt: creates those that don't exist, and returns the
     * rest as they are.
     *
     * @internal
     *
     * @param  array<StockUnit|StockUnitData|int|string>  $units
     * @return list<StockUnit>
     */
    public function firstOrCreate(Variant $variant, array $units): array
    {
        return $this->register($variant, $units, reuse: true);
    }

    /**
     * @param  array<StockUnit|StockUnitData|int|string>  $units
     * @return list<StockUnit>
     */
    private function register(Variant $variant, array $units, bool $reuse): array
    {
        if (! Inventory::feature('serials')) {
            throw InvalidProduct::featureDisabled('serial', 'serials');
        }

        return DB::transaction(function () use ($variant, $units, $reuse): array {
            // The inserts take a shared lock on the variant; a posting in the same transaction needs it exclusive.
            VariantLocks::acquire([$variant->id]);

            if (Lots::currentTracking($variant) !== TrackingType::Serial) {
                throw InvalidStockUnit::notSerialTracked($variant->sku);
            }

            $result = [];

            foreach (StockUnits::locate($variant, $units) as $unit) {
                if ($unit instanceof StockUnit) {
                    $result[] = $reuse ? $unit : throw InvalidStockUnit::duplicateSerial($unit->serial_number, $variant->sku);

                    continue;
                }

                $result[] = $this->create($variant, $unit, $reuse);
            }

            return $result;
        });
    }

    private function create(Variant $variant, StockUnitData $data, bool $reuse): StockUnit
    {
        $model = Inventory::model('stock_unit', StockUnit::class);
        $unit = new $model([
            'variant_id' => $variant->id,
            'serial_number' => StockUnits::normalize($data->serialNumber),
            'lot_id' => StockUnits::lotId($variant, $data->lot),
        ]);
        $unit->setCustomFields($data->customFields);

        try {
            // Insert before any locking read: locking a serial that doesn't exist takes a gap lock,
            // and two receipts of different variants would deadlock on their inserts.
            DB::transaction(fn () => $unit->save());
        } catch (UniqueConstraintViolationException) {
            // Another receipt created it first. Locking read: our snapshot may predate it.
            $existing = $reuse ? StockUnits::locate($variant, [$data], locking: true)[0] : null;

            return $existing instanceof StockUnit ? $existing : throw InvalidStockUnit::duplicateSerial($unit->serial_number, $variant->sku);
        }

        return $unit;
    }
}
