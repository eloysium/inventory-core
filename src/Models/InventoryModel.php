<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Model;

/**
 * Base for every package model: applies the configured table prefix.
 */
abstract class InventoryModel extends Model
{
    /** Unprefixed table name. */
    protected string $baseTable;

    public function getTable(): string
    {
        return Inventory::table($this->baseTable);
    }
}
