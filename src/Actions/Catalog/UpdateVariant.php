<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\UnknownAttribute;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Skus;
use Eloysium\Inventory\Support\StockPresence;
use Illuminate\Support\Facades\DB;

final class UpdateVariant
{
    private const ALLOWED = [
        'sku', 'name', 'options', 'barcode', 'standard_cost', 'is_active',
        'weight', 'length', 'width', 'height', 'custom_fields',
    ];

    /** @param array<string, mixed> $attributes */
    public function __invoke(Variant $variant, array $attributes): Variant
    {
        foreach (array_keys($attributes) as $key) {
            if (! in_array($key, self::ALLOWED, true)) {
                throw UnknownAttribute::for('variant', (string) $key);
            }
        }

        if (isset($attributes['sku'])) {
            $sku = Skus::normalize((string) $attributes['sku']);
            $model = Inventory::model('variant', Variant::class);

            if ($model::withTrashed()->where('sku', $sku)->whereKeyNot($variant->id)->exists()) {
                throw InvalidProduct::duplicateSku($sku);
            }

            $attributes['sku'] = $sku;
        }

        if (array_key_exists('barcode', $attributes)) {
            $attributes['barcode'] = Skus::barcode(is_string($attributes['barcode']) ? $attributes['barcode'] : null);
        }

        if (array_key_exists('standard_cost', $attributes) && $attributes['standard_cost'] !== null) {
            /** @var int|string $cost */
            $cost = $attributes['standard_cost'];
            $attributes['standard_cost'] = (string) Quantity::of($cost);
        }

        $customFields = $attributes['custom_fields'] ?? null;
        unset($attributes['custom_fields']);

        $variant->fill($attributes);

        if (is_array($customFields)) {
            /** @var array<string, mixed> $customFields */
            $variant->setCustomFields($customFields);
        }

        $deactivating = $variant->isDirty('is_active') && ! $variant->is_active;

        DB::transaction(function () use ($variant, $deactivating): void {
            if ($deactivating) {
                StockPresence::assertNone([$variant->id]);
            }

            $variant->save();
        });

        return $variant;
    }
}
