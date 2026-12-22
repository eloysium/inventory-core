<?php

namespace Eloysium\Inventory\Support;

use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Variant;

final class Resolve
{
    public static function variant(Variant|int $variant): Variant
    {
        return $variant instanceof Variant ? $variant : Inventory::model('variant', Variant::class)::query()->findOrFail($variant);
    }

    public static function location(Location|int $location): Location
    {
        return $location instanceof Location ? $location : Inventory::model('location', Location::class)::query()->findOrFail($location);
    }
}
