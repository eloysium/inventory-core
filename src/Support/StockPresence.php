<?php

namespace Eloysium\Inventory\Support;

use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\Variant;
use Illuminate\Support\Facades\DB;

/**
 * Refuses to deactivate or archive variants that still hold stock anywhere,
 * Transit included: the ledger rejects inactive variants, so their stock
 * could never be moved, received or reversed again.
 */
final class StockPresence
{
    /** @param  array<int>  $variantIds */
    public static function assertNone(array $variantIds): void
    {
        if ($variantIds === []) {
            return;
        }

        DB::transaction(function () use ($variantIds): void {
            sort($variantIds);

            // Same order as the ledger (spec §5.1): variants, then levels. Holding the
            // variant locks keeps postings out until the caller's transaction commits.
            $variants = Inventory::model('variant', Variant::class)::query()->withTrashed()
                ->whereKey($variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $held = Inventory::model('stock_level', StockLevel::class)::query()
                ->whereIn('variant_id', $variantIds)
                ->where(fn ($q) => $q->where('on_hand', '!=', 0)->orWhere('reserved', '!=', 0))
                ->orderBy('variant_id')->orderBy('location_id')
                ->sharedLock()
                ->first();

            if ($held !== null) {
                throw InvalidProduct::hasStock($variants[$held->variant_id]->sku);
            }
        });
    }
}
