<?php

namespace Eloysium\Inventory\Actions\Units;

use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\UnitOfMeasure;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Units;

/**
 * Converts quantities between a product's units, e.g. 2 box -> 24 pcs.
 */
final class ConvertQuantity
{
    /** Convert a quantity in $unit to the product's base unit (exact, precision-checked). */
    public function toBase(Product $product, Quantity|int|string $quantity, UnitOfMeasure|int|string $unit): Quantity
    {
        $factor = Units::factorToBase($product, Units::resolve($unit));

        return Quantity::of($quantity)
            ->multipliedBy($factor)
            ->assertPrecision($product->baseUnit->precision);
    }

    /** Convert a base-unit quantity to $unit (rounded half-up to 6 places, for display). */
    public function fromBase(Product $product, Quantity|int|string $quantity, UnitOfMeasure|int|string $unit): Quantity
    {
        $factor = Units::factorToBase($product, Units::resolve($unit));

        return Quantity::of($quantity)->dividedBy($factor);
    }
}
