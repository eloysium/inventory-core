<?php

namespace Eloysium\Inventory\Reports;

use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Location;

/** @internal Helpers shared by reports. */
final class Report
{
    /** @return array<string, mixed> */
    public static function meta(string $name, ReportFilter $filter): array
    {
        return [
            'report' => $name,
            'filter' => $filter,
            'currency' => config('inventory.costing.currency'),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Ids of the given locations and all their descendants.
     *
     * @param  list<int>  $locationIds
     * @return list<int>
     */
    public static function subtreeIds(array $locationIds): array
    {
        $ids = [];
        $model = Inventory::model('location', Location::class);

        foreach ($model::query()->whereKey($locationIds)->get() as $root) {
            $ids = [...$ids, $root->id, ...$root->descendants()->pluck('id')->all()];
        }

        return array_values(array_unique($ids));
    }
}
