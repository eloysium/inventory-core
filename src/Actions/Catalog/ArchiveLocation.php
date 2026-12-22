<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockLevel;
use Illuminate\Support\Facades\DB;

/**
 * Deactivates a location. Children must be archived first, and it must hold no stock.
 *
 * The location row is locked for update before anything is read. A posting
 * holds a shared lock on its destination rows (spec §5.1), so a receipt in
 * flight finishes first and its stock is then seen here, or the posting
 * waits and sees the location archived.
 *
 * Call it outside an open transaction: under MySQL REPEATABLE READ, a caller's
 * earlier reads fix the snapshot, and the stock check could miss a receipt
 * committed since.
 */
final class ArchiveLocation
{
    public function __invoke(Location $location): Location
    {
        return DB::transaction(function () use ($location): Location {
            $model = Inventory::model('location', Location::class);
            $locked = $model::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

            if ($locked->is_system) {
                throw InvalidLocation::systemLocation($locked->full_code);
            }

            if ($locked->children()->where('is_active', true)->exists()) {
                throw InvalidLocation::hasActiveChildren($locked->full_code);
            }

            $hasStock = Inventory::model('stock_level', StockLevel::class)::query()
                ->where('location_id', $locked->id)
                ->where(fn ($q) => $q->where('on_hand', '!=', 0)->orWhere('reserved', '!=', 0))
                ->exists();

            if ($hasStock) {
                throw InvalidLocation::hasStock($locked->full_code);
            }

            $locked->is_active = false;
            $locked->save();

            return $location->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
