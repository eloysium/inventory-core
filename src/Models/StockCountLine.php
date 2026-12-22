<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $count_id
 * @property int $variant_id
 * @property int $location_id
 * @property string $expected_quantity
 * @property string|null $counted_quantity
 * @property Carbon|null $counted_at
 * @property int|null $as_of_movement_id
 * @property string|null $counted_by
 * @property string|null $system_quantity
 * @property string|null $difference_quantity
 * @property string|null $difference_cost
 * @property string|null $reason
 * @property-read Variant $variant
 * @property-read Location $location
 * @property-read StockCount $stockCount
 */
class StockCountLine extends InventoryModel
{
    protected string $baseTable = 'stock_count_lines';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'expected_quantity' => 'decimal:6',
            'counted_quantity' => 'decimal:6',
            'counted_at' => 'datetime',
            'as_of_movement_id' => 'integer',
            'system_quantity' => 'decimal:6',
            'difference_quantity' => 'decimal:6',
            'difference_cost' => 'decimal:6',
        ];
    }

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('variant', Variant::class), 'variant_id')->withTrashed();
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('location', Location::class), 'location_id');
    }

    /** @return BelongsTo<StockCount, $this> */
    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('stock_count', StockCount::class), 'count_id');
    }
}
