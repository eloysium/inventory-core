<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Support\StockPresence;
use Illuminate\Support\Facades\DB;

/**
 * Soft-deletes a product and all its variants. History stays intact.
 */
final class ArchiveProduct
{
    public function __invoke(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            StockPresence::assertNone($product->variants()->pluck('id')->map(fn ($id): int => (int) $id)->all());

            // lazyById, not each(): soft-deleted rows leave the query, which would make offset paging skip rows.
            foreach ($product->variants()->lazyById() as $variant) {
                $variant->is_active = false;
                $variant->save();
                $variant->delete();
            }

            $product->is_active = false;
            $product->save();
            $product->delete();
        });
    }
}
