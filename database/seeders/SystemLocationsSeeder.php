<?php

namespace Eloysium\Inventory\Database\Seeders;

use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Location;
use Illuminate\Database\Seeder;

/**
 * Seeds the virtual locations the ledger moves stock to and from.
 * Idempotent: looked up by usage, never by id.
 */
class SystemLocationsSeeder extends Seeder
{
    /** @var array<string, array{0: string, 1: string}> usage => [code, name] */
    public const LOCATIONS = [
        'supplier' => ['SUPPLIERS', 'Suppliers'],
        'customer' => ['CUSTOMERS', 'Customers'],
        'adjustment' => ['ADJUSTMENT', 'Inventory Adjustment'],
        'scrap' => ['SCRAP', 'Scrap'],
        'transit' => ['TRANSIT', 'Transit'],
    ];

    public function run(): void
    {
        $model = Inventory::model('location', Location::class);

        foreach (self::LOCATIONS as $usage => [$code, $name]) {
            $model::query()->firstOrCreate(
                ['is_system' => true, 'usage' => $usage],
                [
                    'type' => LocationType::Virtual,
                    'code' => $code,
                    'full_code' => $code,
                    'name' => $name,
                    // Transit holds stock between ship and receive, so it is projected.
                    'is_stockable' => $usage === LocationUsage::Transit->value,
                    'is_active' => true,
                ],
            );
        }
    }
}
