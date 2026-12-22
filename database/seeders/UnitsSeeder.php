<?php

namespace Eloysium\Inventory\Database\Seeders;

use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\UnitOfMeasure;
use Illuminate\Database\Seeder;

class UnitsSeeder extends Seeder
{
    /** @var list<array{0: string, 1: string, 2: string, 3: int}> code, name, dimension, precision */
    public const UNITS = [
        ['pcs', 'Piece', 'count', 0],
        ['box', 'Box', 'count', 0],
        ['pack', 'Pack', 'count', 0],
        ['dozen', 'Dozen', 'count', 0],
        ['kg', 'Kilogram', 'mass', 3],
        ['g', 'Gram', 'mass', 0],
        ['l', 'Liter', 'volume', 3],
        ['ml', 'Milliliter', 'volume', 0],
        ['m', 'Meter', 'length', 3],
        ['cm', 'Centimeter', 'length', 1],
    ];

    public function run(): void
    {
        $model = Inventory::model('unit', UnitOfMeasure::class);

        foreach (self::UNITS as [$code, $name, $dimension, $precision]) {
            $model::query()->firstOrCreate(
                ['code' => $code],
                ['name' => $name, 'dimension' => $dimension, 'precision' => $precision],
            );
        }
    }
}
