<?php

namespace Eloysium\Inventory\Support;

use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Variant;

/**
 * Locks variants in the ledger's order (spec §5.1) before rows that reference
 * them are inserted. Each such insert takes a shared foreign key lock on its
 * variant, in insert order: against a posting that locks the same variants in
 * id order, that deadlocks. Call it inside the transaction, after taking a
 * document number and before the inserts.
 */
final class VariantLocks
{
    /** @param  array<int>  $variantIds */
    public static function acquire(array $variantIds): void
    {
        if ($variantIds === []) {
            return;
        }

        $variantIds = array_values(array_unique($variantIds));
        sort($variantIds);

        Inventory::model('variant', Variant::class)::query()->withTrashed()
            ->whereKey($variantIds)->orderBy('id')->lockForUpdate()->get(['id']);
    }
}
