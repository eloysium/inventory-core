<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Exceptions\InvalidLot;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Exceptions\UnknownAttribute;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Support\StockUnits;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Corrects a unit's serial number, lot or custom fields. Its location, status and cost follow the ledger. */
final class UpdateStockUnit
{
    private const ALLOWED = ['serial_number', 'lot_id', 'custom_fields'];

    /** @param array<string, mixed> $attributes */
    public function __invoke(StockUnit $unit, array $attributes): StockUnit
    {
        foreach (array_keys($attributes) as $key) {
            if (! in_array($key, self::ALLOWED, true)) {
                throw UnknownAttribute::for('stock_unit', (string) $key);
            }
        }

        $locked = DB::transaction(function () use ($unit, $attributes): StockUnit {
            // Variant before unit, as in a posting (spec §5.1). Then work on the stored
            // unit, not the given model, which may be older than its last movement.
            VariantLocks::acquire([$unit->variant_id]);
            $locked = Inventory::model('stock_unit', StockUnit::class)::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
            $this->fill($locked, $attributes);

            try {
                DB::transaction(fn () => $locked->save());
            } catch (UniqueConstraintViolationException) {
                throw InvalidStockUnit::duplicateSerial($locked->serial_number, $locked->variant->sku);
            }

            return $locked;
        });

        return $unit->setRawAttributes($locked->getAttributes(), true);
    }

    /** @param array<string, mixed> $attributes */
    private function fill(StockUnit $unit, array $attributes): void
    {
        if (array_key_exists('serial_number', $attributes)) {
            $serial = $attributes['serial_number'];
            $unit->serial_number = StockUnits::normalize(is_scalar($serial) ? (string) $serial : '');
        }

        if (array_key_exists('lot_id', $attributes)) {
            $lot = $attributes['lot_id'];
            $unit->lot_id = match (true) {
                $lot === null, is_int($lot) => StockUnits::lotId($unit->variant, $lot),
                is_string($lot) && ctype_digit($lot) => StockUnits::lotId($unit->variant, (int) $lot),
                default => throw InvalidLot::unknown(is_scalar($lot) ? (string) $lot : '', $unit->variant->sku),
            };
        }

        if (is_array($attributes['custom_fields'] ?? null)) {
            /** @var array<string, mixed> $fields */
            $fields = $attributes['custom_fields'];
            $unit->setCustomFields($fields);
        }
    }
}
