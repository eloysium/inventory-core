<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Exceptions\UnknownAttribute;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Support\LocationPaths;
use Illuminate\Support\Facades\DB;

/**
 * Renames or re-codes a location. A code change rewrites full_code for the
 * whole subtree. Use MoveLocation to change the parent, ArchiveLocation to deactivate.
 */
final class UpdateLocation
{
    private const ALLOWED = ['code', 'name', 'is_stockable', 'custom_fields'];

    /** @param array<string, mixed> $attributes */
    public function __invoke(Location $location, array $attributes): Location
    {
        foreach (array_keys($attributes) as $key) {
            if (! in_array($key, self::ALLOWED, true)) {
                throw UnknownAttribute::for('location', (string) $key);
            }
        }

        if ($location->is_system) {
            throw InvalidLocation::systemLocation($location->full_code);
        }

        return DB::transaction(function () use ($location, $attributes): Location {
            $locked = LocationPaths::lockSubtree($location);

            if (isset($attributes['code'])) {
                $code = LocationPaths::normalizeCode((string) $attributes['code']);

                if ($code !== $locked->code) {
                    $newFullCode = LocationPaths::join($locked->parent?->full_code, $code);
                    LocationPaths::assertAvailable($newFullCode);
                    LocationPaths::rewriteSubtree($locked, $newFullCode);
                    $locked->code = $code;
                    $locked->full_code = $newFullCode;
                }
            }

            if (isset($attributes['name'])) {
                $locked->name = (string) $attributes['name'];
            }

            if (isset($attributes['is_stockable'])) {
                $locked->is_stockable = (bool) $attributes['is_stockable'];
            }

            if (isset($attributes['custom_fields']) && is_array($attributes['custom_fields'])) {
                /** @var array<string, mixed> $fields */
                $fields = $attributes['custom_fields'];
                $locked->setCustomFields($fields);
            }

            $locked->save();

            return $location->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
