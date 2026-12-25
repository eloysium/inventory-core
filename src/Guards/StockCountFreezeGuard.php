<?php

namespace Eloysium\Inventory\Guards;

use Eloysium\Inventory\Contracts\MovementGuard;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockCount;
use Illuminate\Database\Eloquent\Collection;

/**
 * Blocks movements into or out of a location subtree while a count with
 * freeze_location is counting (spec §4.3). Registered by the service provider.
 */
final class StockCountFreezeGuard implements MovementGuard
{
    public function check(MovementBatch $batch): void
    {
        $locations = [];

        foreach ($batch->lines as $line) {
            array_push($locations, $line->from, $line->to);
        }

        $frozen = self::lockFreezes($locations);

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

    /**
     * The counts freezing any of these locations, under a shared lock. Counts
     * come before variants in the lock order (spec §5.1): RecordCount holds
     * its count while it inserts a line, which locks the variant. An Action
     * that locks variants itself before posting calls this first.
     *
     * @param  list<Location>  $locations
     * @return Collection<int, StockCount>
     */
    public static function lockFreezes(array $locations): Collection
    {
        if (! Inventory::feature('stock_counts')) {
            return new Collection;
        }

        // Each location with all its ancestors: a count on any of them freezes it.
        $codes = [];

        foreach ($locations as $location) {
            $path = '';

            foreach (explode(Location::PATH_SEPARATOR, $location->full_code) as $segment) {
                $path = $path === '' ? $segment : $path.Location::PATH_SEPARATOR.$segment;
                $codes[$path] = true;
            }
        }

        // Locking read: sees a count started since this transaction's snapshot (MySQL REPEATABLE READ),
        // and holds off its completion until we commit. MySQL also waits for a StartStockCount in flight.
        // Postgres doesn't (it still sees a draft), so a posting that overlaps the start may commit after
        // it. The count stays right: RecordCount notes what the system has under the variant lock.
        return Inventory::model('stock_count', StockCount::class)::query()
            ->with('location')
            ->where('status', StockCountStatus::Counting)
            ->where('freeze_location', true)
            ->whereHas('location', fn ($q) => $q->whereIn('full_code', array_keys($codes)))
            ->sharedLock()
            ->get();
    }
}
