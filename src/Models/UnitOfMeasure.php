<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Enums\UnitDimension;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property UnitDimension $dimension
 * @property int $precision
 */
class UnitOfMeasure extends InventoryModel
{
    protected string $baseTable = 'units_of_measure';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['dimension' => UnitDimension::class, 'precision' => 'integer'];
    }
}
