<?php

namespace Eloysium\Inventory\Contracts;

use Eloysium\Inventory\Models\Product;

interface SkuGenerator
{
    /** Return a new SKU for a variant of the given product. Must be unique. */
    public function generate(Product $product): string;
}
