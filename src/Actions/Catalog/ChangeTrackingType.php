<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\TrackingTypeLocked;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\StockMovement;

/**
 * Allowed only while none of the product's variants has a stock movement.
 */
final class ChangeTrackingType
{
    public function __invoke(Product $product, TrackingType $type): Product
    {
        $feature = $type->requiredFeature();

        if ($feature !== null && ! Inventory::feature($feature)) {
            throw InvalidProduct::featureDisabled($type->value, $feature);
        }

        $movements = Inventory::model('stock_movement', StockMovement::class)::query()
            ->whereIn('variant_id', $product->variants()->withTrashed()->select('id'))
            ->exists();

        if ($movements) {
            throw TrackingTypeLocked::forProduct($product->name);
        }

        $product->tracking_type = $type;
        $product->save();

        return $product;
    }
}
