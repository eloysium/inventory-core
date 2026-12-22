<?php

namespace Eloysium\Inventory\Guards;

use Eloysium\Inventory\Contracts\MovementGuard;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockCount;

/**
 * Blocks movements into or out of a location subtree while a count with
 * freeze_location is counting (spec §4.3). Registered by the service provider.
 */
final class StockCountFreezeGuard implements MovementGuard
{
    public function check(MovementBatch $batch): void
    {
        if (! Inventory::feature('stock_counts')) {
            return;
        }

        // Every location this batch touches, with all its ancestors: a count on any of them freezes it.
        $codes = [];

        foreach ($batch->lines as $line) {
            foreach ([$line->from, $line->to] as $location) {
                $path = '';

                foreach (explode(Location::PATH_SEPARATOR, $location->full_code) as $segment) {
                    $path = $path === '' ? $segment : $path.Location::PATH_SEPARATOR.$segment;
                    $codes[$path] = true;
                }
            }
        }

        // Locking read: waits for a StartStockCount in flight, and sees one committed since this
        // transaction's snapshot (MySQL REPEATABLE READ).
        $frozen = Inventory::model('stock_count', StockCount::class)::query()
            ->with('location')
            ->where('status', StockCountStatus::Counting)
            ->where('freeze_location', true)
            ->whereHas('location', fn ($q) => $q->whereIn('full_code', array_keys($codes)))
            ->sharedLock()
            ->get();

        if ($frozen->isEmpty()) {
            return;
        }

        foreach ($batch->lines as $line) {
            foreach ([$line->from, $line->to] as $location) {
                foreach ($frozen as $count) {
                    if ($location->id === $count->location_id || $location->isDescendantOf($count->location)) {
                        throw InvalidMovement::locationFrozen($location->full_code, $count->number);
                    }
                }
            }
        }
    }
}
