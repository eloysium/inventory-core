<?php

namespace Eloysium\Inventory\Models;

/**
 * @property int $id
 * @property string $key
 * @property string $prefix
 * @property int $next_value
 * @property int $padding
 */
class Sequence extends InventoryModel
{
    protected string $baseTable = 'sequences';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['next_value' => 'integer', 'padding' => 'integer'];
    }
}
