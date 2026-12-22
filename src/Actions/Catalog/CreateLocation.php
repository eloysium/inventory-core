<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Data\LocationData;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Support\LocationPaths;
use Illuminate\Support\Facades\DB;

final class CreateLocation
{
    public function __invoke(LocationData $data): Location
    {
        $code = LocationPaths::normalizeCode($data->code);
        self::assertTypeMatchesUsage($data->type, $data->usage);

        return DB::transaction(function () use ($data, $code): Location {
            // Locking the parent makes this wait for any move/re-code of its subtree.
            $parent = LocationPaths::lockParent($data->parentId);

            if ($parent && $data->usage === LocationUsage::Internal && $parent->usage !== LocationUsage::Internal) {
                throw InvalidLocation::virtualParent();
            }

            $fullCode = LocationPaths::join($parent?->full_code, $code);
            LocationPaths::assertAvailable($fullCode);

            $model = Inventory::model('location', Location::class);
            $location = new $model([
                'parent_id' => $parent?->id,
                'type' => $data->type,
                'usage' => $data->usage,
                'code' => $code,
                'full_code' => $fullCode,
                'name' => $data->name,
                'is_stockable' => $data->isStockable,
                'is_active' => true,
                'is_system' => false,
            ]);
            $location->setCustomFields($data->customFields);
            $location->save();

            return $location;
        });
    }

    public static function assertTypeMatchesUsage(LocationType $type, LocationUsage $usage): void
    {
        if (($type === LocationType::Virtual) !== $usage->isVirtual()) {
            throw InvalidLocation::typeUsageMismatch($type->value, $usage->value);
        }
    }
}
