<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Contracts\SkuGenerator;
use Eloysium\Inventory\Data\VariantData;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Skus;

final class CreateVariant
{
    public function __construct(private readonly SkuGenerator $skus) {}

    public function __invoke(Product $product, VariantData $data): Variant
    {
        $model = Inventory::model('variant', Variant::class);

        $sku = $data->sku !== null && trim($data->sku) !== ''
            ? Skus::normalize($data->sku)
            : Skus::normalize($this->skus->generate($product));

        if ($model::withTrashed()->where('sku', $sku)->exists()) {
            throw InvalidProduct::duplicateSku($sku);
        }

        $variant = new $model([
            'product_id' => $product->id,
            'sku' => $sku,
            'name' => $data->name,
            'options' => $data->options,
            'barcode' => Skus::barcode($data->barcode),
            'standard_cost' => $data->standardCost === null ? null : (string) Quantity::of($data->standardCost),
            'is_active' => $data->isActive,
        ]);
        $variant->setCustomFields($data->customFields);
        $variant->save();

        return $variant;
    }
}
