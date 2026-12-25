<?php

namespace Eloysium\Inventory\Support;

use Eloysium\Inventory\Data\StockUnitData;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Exceptions\InvalidLot;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;
use Illuminate\Support\Str;

/**
 * Looks serial units up by model, id or serial number, and applies the
 * tracking rules: serial-tracked variants need units, all others take none.
 * An int is always an id; pass serial numbers as strings.
 */
final class StockUnits
{
    public const MAX_LENGTH = 64;

    /** Trimmed and upper-cased, so uniqueness behaves the same on every database. */
    public static function normalize(string $serial): string
    {
        $serial = Str::upper(trim($serial));

        if ($serial === '' || mb_strlen($serial) > self::MAX_LENGTH) {
            throw InvalidStockUnit::invalidSerial($serial, self::MAX_LENGTH);
        }

        return $serial;
    }

    /** Whether the variant needs units. Throws when it needs them and none are given, or the reverse. */
    public static function required(Variant $variant, bool $given): bool
    {
        $serial = $variant->product->tracking_type === TrackingType::Serial;

        if ($serial && ! $given) {
            throw InvalidMovement::serialRequired($variant->sku);
        }

        if (! $serial && $given) {
            throw InvalidStockUnit::notSerialTracked($variant->sku);
        }

        return $serial;
    }

    /** The unit for a line of this variant: null when it takes none. */
    public static function for(Variant $variant, StockUnit|int|string|null $unit): ?StockUnit
    {
        return $unit === null
            ? self::all($variant, null)[0] ?? null
            : self::all($variant, [$unit])[0] ?? null;
    }

    /**
     * The existing units for a move of this variant, in the order given;
     * empty when it takes none.
     *
     * @param  array<StockUnit|StockUnitData|int|string>|null  $units
     * @return list<StockUnit>
     */
    public static function all(Variant $variant, ?array $units): array
    {
        if ($units === null || $units === []) {
            self::required($variant, false);

            return [];
        }

        self::required($variant, true);
        $found = [];

        foreach (self::locate($variant, $units) as $unit) {
            $found[] = $unit instanceof StockUnit ? $unit : throw InvalidStockUnit::unknown($unit->serialNumber, $variant->sku);
        }

        return $found;
    }

    /**
     * Each unit, or the data to create it from when the variant has no such
     * serial number yet. Refuses a unit listed twice.
     *
     * @param  array<StockUnit|StockUnitData|int|string>  $units
     * @return list<StockUnit|StockUnitData>
     */
    public static function locate(Variant $variant, array $units, bool $locking = false): array
    {
        $ids = [];
        $serials = [];

        foreach ($units as $unit) {
            if (is_int($unit)) {
                $ids[] = $unit;
            } elseif (! $unit instanceof StockUnit) {
                $serials[] = self::serial($unit);
            }
        }

        $byId = [];
        $bySerial = [];

        foreach (['id' => $ids, 'serial_number' => $serials] as $column => $values) {
            foreach (array_chunk($values, 1000) as $chunk) {
                $rows = Inventory::model('stock_unit', StockUnit::class)::query()
                    ->where('variant_id', $variant->id)->whereIn($column, $chunk)
                    ->when($locking, fn ($q) => $q->sharedLock())->get();

                foreach ($rows as $row) {
                    $byId[$row->id] = $row;
                    // Keyed by the exact serial: accent-insensitive MySQL collations also return É1 for E1.
                    $bySerial[$row->serial_number] = $row;
                }
            }
        }

        $result = [];
        $seen = [];

        foreach ($units as $unit) {
            $located = match (true) {
                $unit instanceof StockUnit => $unit->variant_id === $variant->id ? $unit : throw InvalidStockUnit::notOfVariant($unit->serial_number, $variant->sku),
                is_int($unit) => $byId[$unit] ?? throw InvalidStockUnit::unknown('#'.$unit, $variant->sku),
                default => $bySerial[self::serial($unit)] ?? ($unit instanceof StockUnitData ? $unit : new StockUnitData($unit)),
            };

            $serial = $located instanceof StockUnit ? $located->serial_number : self::serial($located);

            if (isset($seen[$serial])) {
                throw InvalidStockUnit::repeated($serial);
            }

            $seen[$serial] = true;

            if ($located instanceof StockUnit && $unit instanceof StockUnitData && $unit->lot !== null && self::lotId($variant, $unit->lot) !== $located->lot_id) {
                throw InvalidStockUnit::differentLot($serial);
            }

            $result[] = $located;
        }

        return $result;
    }

    /**
     * Whether a retried request means the unit its first attempt used. A unit
     * whose serial number was corrected since can only be recognized by model
     * or id, not its old number. A lot given with it is not compared: it may
     * have been corrected since, too.
     */
    public static function same(StockUnit|StockUnitData|int|string|null $unit, ?StockUnit $used): bool
    {
        return match (true) {
            $unit === null || $used === null => $unit === null && $used === null,
            $unit instanceof StockUnit => $unit->id === $used->id,
            is_int($unit) => $unit === $used->id,
            default => self::serial($unit) === $used->serial_number,
        };
    }

    public static function lotId(Variant $variant, Lot|int|string|null $lot): ?int
    {
        if ($lot === null) {
            return null;
        }

        $found = Lots::find($variant, $lot)
            ?? throw InvalidLot::unknown(is_int($lot) ? '#'.$lot : ($lot instanceof Lot ? $lot->code : $lot), $variant->sku);

        return $found->id;
    }

    private static function serial(StockUnitData|string $unit): string
    {
        return self::normalize($unit instanceof StockUnitData ? $unit->serialNumber : $unit);
    }
}
