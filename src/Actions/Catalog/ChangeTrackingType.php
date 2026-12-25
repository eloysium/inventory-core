<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\TrackingTypeLocked;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Support\Facades\DB;

/**
 * Allowed only while none of the product's variants has a stock
 * movement, a lot or a serial unit.
 */
final class ChangeTrackingType
{
    public function __invoke(Product $product, TrackingType $type): Product
    {
        $feature = $type->requiredFeature();

        if ($feature !== null && ! Inventory::feature($feature)) {
            throw InvalidProduct::featureDisabled($type->value, $feature);
        }

        return DB::transaction(function () use ($product, $type): Product {
            $variantIds = $product->variants()->withTrashed()->pluck('id')->all();

            // Postings, CreateLot and RegisterStockUnits hold the variant locks and re-read the tracking type under
            // them, so none can slip in between these checks and the save. Locking reads:
            // our snapshot may be older than what they committed while we waited.
            VariantLocks::acquire($variantIds);

            foreach (['stock_movement' => StockMovement::class, 'lot' => Lot::class, 'stock_unit' => StockUnit::class] as $key => $class) {
                if (Inventory::model($key, $class)::query()->whereIn('variant_id', $variantIds)->sharedLock()->first(['id']) !== null) {
                    throw TrackingTypeLocked::forProduct($product->name);
                }
            }

            $product->tracking_type = $type;
            $product->save();

            return $product;
        });
    }
}
