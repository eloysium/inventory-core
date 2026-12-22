<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Exceptions\UnknownAttribute;
use Eloysium\Inventory\Models\Product;

/**
 * Updates descriptive attributes. type, tracking_type and base_unit_id are
 * fixed at creation: changing them safely depends on the stock ledger.
 */
final class UpdateProduct
{
    private const ALLOWED = ['name', 'description', 'category_id', 'is_active', 'custom_fields'];

    /** @param array<string, mixed> $attributes */
    public function __invoke(Product $product, array $attributes): Product
    {
        foreach (array_keys($attributes) as $key) {
            if (! in_array($key, self::ALLOWED, true)) {
                throw UnknownAttribute::for('product', (string) $key);
            }
        }

        $customFields = $attributes['custom_fields'] ?? null;
        unset($attributes['custom_fields']);

        $product->fill($attributes);

        if (is_array($customFields)) {
            /** @var array<string, mixed> $customFields */
            $product->setCustomFields($customFields);
        }

        $product->save();

        return $product;
    }
}
