<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An alternative unit for a product: 1 {unit} = {factor} base units.
 *
 * @property int $id
 * @property int $product_id
 * @property int $unit_id
 * @property string $factor
 * @property bool $is_purchase_default
 * @property bool $is_sales_default
 * @property-read UnitOfMeasure $unit
 */
class ProductUnit extends InventoryModel
{
    protected string $baseTable = 'product_units';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'factor' => 'decimal:6',
            'is_purchase_default' => 'boolean',
            'is_sales_default' => 'boolean',
        ];
    }

    /** @return BelongsTo<UnitOfMeasure, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('unit', UnitOfMeasure::class), 'unit_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('product', Product::class), 'product_id');
    }
}
