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
 * @property int|null $lot_id
 * @property int|null $stock_unit_id
 * @property int $lot_key
 * @property int $unit_key
 * @property string $expected_quantity
 * @property string|null $counted_quantity
 * @property Carbon|null $counted_at
 * @property int|null $unit_movement_id
 * @property int|null $unit_location_id
 * @property string|null $counted_by
 * @property string|null $system_quantity
 * @property string|null $difference_quantity
 * @property string|null $difference_cost
 * @property string|null $reason
 * @property-read Variant $variant
 * @property-read Location $location
 * @property-read Lot|null $lot
 * @property-read StockUnit|null $stockUnit
 * @property-read Location|null $unitLocation
 * @property-read StockCount $stockCount
 */
class StockCountLine extends InventoryModel
{
    protected string $baseTable = 'stock_count_lines';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saving(function (self $line): void {
            $line->lot_key = $line->lot_id ?? 0;
            $line->unit_key = $line->stock_unit_id ?? 0;
        });
    }

    protected function casts(): array
    {
        return [
            'lot_key' => 'integer',
            'unit_key' => 'integer',
            'expected_quantity' => 'decimal:6',
            'counted_quantity' => 'decimal:6',
            'counted_at' => 'datetime',
            'unit_movement_id' => 'integer',
            'unit_location_id' => 'integer',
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

    /** @return BelongsTo<Location, $this> Where the system had the serial unit when it was counted. */
    public function unitLocation(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('location', Location::class), 'unit_location_id');
    }

    /** @return BelongsTo<StockCount, $this> */
    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('stock_count', StockCount::class), 'count_id');
    }
}
