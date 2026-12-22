<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Support\LocationPaths;
use Illuminate\Support\Facades\DB;

final class MoveLocation
{
    public function __invoke(Location $location, ?Location $newParent): Location
    {
        if ($location->is_system) {
            throw InvalidLocation::systemLocation($location->full_code);
        }

        return DB::transaction(function () use ($location, $newParent): Location {
            // Re-read both under lock; the caller's copies may be stale.
            $locked = LocationPaths::lockSubtree($location);
            $parent = LocationPaths::lockParent($newParent?->id, $locked->parent_id);

            if ($parent && ($parent->id === $locked->id || $parent->isDescendantOf($locked))) {
                throw InvalidLocation::cycle();
            }

            if ($parent && $locked->usage === LocationUsage::Internal && $parent->usage !== LocationUsage::Internal) {
                throw InvalidLocation::virtualParent();
            }

            $newFullCode = LocationPaths::join($parent?->full_code, $locked->code);

            if ($newFullCode !== $locked->full_code) {
                LocationPaths::assertAvailable($newFullCode);
                LocationPaths::rewriteSubtree($locked, $newFullCode);
            }

            $locked->parent_id = $parent?->id;
            $locked->full_code = $newFullCode;
            $locked->save();

            return $location->setRawAttributes($locked->getAttributes(), true)->unsetRelation('parent');
        });
    }
}
