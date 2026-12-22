<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Data\ProductData;
use Eloysium\Inventory\Data\ProductUnitData;
use Eloysium\Inventory\Data\VariantData;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\InvalidUnitConversion;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Units;
use Illuminate\Support\Facades\DB;

/**
 * Creates a product together with its default variant and unit conversions.
 */
final class CreateProduct
{
    public function __construct(private readonly CreateVariant $createVariant) {}

    public function __invoke(ProductData $data): Product
    {
        $feature = $data->trackingType->requiredFeature();

        if ($feature !== null && ! Inventory::feature($feature)) {
            throw InvalidProduct::featureDisabled($data->trackingType->value, $feature);
        }

        return DB::transaction(function () use ($data): Product {
            $model = Inventory::model('product', Product::class);
            $baseUnit = Units::resolve($data->baseUnit);

            $product = new $model([
                'category_id' => $data->categoryId,
                'name' => $data->name,
                'description' => $data->description,
                'type' => $data->type,
                'tracking_type' => $data->trackingType,
                'base_unit_id' => $baseUnit->id,
                'is_active' => $data->isActive,
            ]);
            $product->setCustomFields($data->customFields);
            $product->save();

            foreach ($data->units as $unit) {
                $this->addUnit($product, $baseUnit->id, $unit);
            }

            $variant = ($this->createVariant)($product, $data->defaultVariant ?? new VariantData);

            $product->default_variant_id = $variant->id;
            $product->save();

            return $product->refresh();
        });
    }

    private function addUnit(Product $product, int $baseUnitId, ProductUnitData $data): void
    {
        $unit = Units::resolve($data->unit);

        if ($unit->id === $baseUnitId) {
            throw InvalidUnitConversion::between($unit->code, $unit->code);
        }

        $factor = Quantity::of($data->factor)->assertPositive();

        $product->units()->create([
            'unit_id' => $unit->id,
            'factor' => (string) $factor,
            'is_purchase_default' => $data->isPurchaseDefault,
            'is_sales_default' => $data->isSalesDefault,
        ]);
    }
}
