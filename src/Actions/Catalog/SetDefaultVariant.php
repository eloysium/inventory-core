<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\Variant;

final class SetDefaultVariant
{
    public function __invoke(Product $product, Variant $variant): Product
    {
        if ($variant->product_id !== $product->id || $variant->trashed()) {
            throw InvalidProduct::variantNotOfProduct();
        }

        $product->default_variant_id = $variant->id;
        $product->save();

        return $product;
    }
}
