<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Models\Location;

/**
 * Deactivates a location. Children must be archived first.
 * The "no stock on hand" rule is added with the stock ledger (M2).
 */
final class ArchiveLocation
{
    public function __invoke(Location $location): Location
    {
        if ($location->is_system) {
            throw InvalidLocation::systemLocation($location->full_code);
        }

        if ($location->children()->where('is_active', true)->exists()) {
            throw InvalidLocation::hasActiveChildren($location->full_code);
        }

        $location->is_active = false;
        $location->save();

        return $location;
    }
}
