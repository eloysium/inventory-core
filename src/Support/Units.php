<?php

namespace Eloysium\Inventory\Support;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Exceptions\InvalidUnitConversion;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\ProductUnit;
use Eloysium\Inventory\Models\UnitOfMeasure;

final class Units
{
    public static function resolve(UnitOfMeasure|int|string $unit): UnitOfMeasure
    {
        if ($unit instanceof UnitOfMeasure) {
            return $unit;
        }

        $model = Inventory::model('unit', UnitOfMeasure::class);

        $found = is_int($unit)
            ? $model::query()->find($unit)
            : $model::query()->where('code', $unit)->first();

        return $found ?? throw InvalidUnitConversion::unknownUnit((string) $unit);
    }

    /**
     * How many base units of the product one $unit represents.
     */
    public static function factorToBase(Product $product, UnitOfMeasure $unit): string
    {
        $base = $product->baseUnit;

        if ($unit->id === $base->id) {
            return '1';
        }

        /** @var ProductUnit|null $productUnit */
        $productUnit = $product->units()->where('unit_id', $unit->id)->first();

        if ($productUnit) {
            return (string) $productUnit->factor;
        }

        /** @var array<string, string> $factors */
        $factors = (array) config('inventory.unit_factors', []);

        if ($unit->dimension === $base->dimension && isset($factors[$unit->code], $factors[$base->code])) {
            return (string) BigDecimal::of($factors[$unit->code])
                ->dividedBy($factors[$base->code], 12, Rounding::halfUp());
        }

        throw InvalidUnitConversion::between($unit->code, $base->code);
    }
}
