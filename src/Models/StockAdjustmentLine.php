<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $adjustment_id
 * @property int $variant_id
 * @property int|null $lot_id
 * @property int|null $stock_unit_id
 * @property string $quantity_delta
 * @property string|null $unit_cost
 * @property-read Variant $variant
 * @property-read Lot|null $lot
 * @property-read StockUnit|null $stockUnit
 */
class StockAdjustmentLine extends InventoryModel
{
    protected string $baseTable = 'stock_adjustment_lines';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity_delta' => 'decimal:6', 'unit_cost' => 'decimal:6'];
    }

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('variant', Variant::class), 'variant_id')->withTrashed();
    }

    /** @return BelongsTo<StockAdjustment, $this> */
    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('stock_adjustment', StockAdjustment::class), 'adjustment_id');
    }

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('lot', Lot::class), 'lot_id');
    }

    /** @return BelongsTo<StockUnit, $this> */
    public function stockUnit(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('stock_unit', StockUnit::class), 'stock_unit_id');
    }
}
