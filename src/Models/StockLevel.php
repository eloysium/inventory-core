<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Support\Quantity;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cached balance per variant x projected location x lot, maintained by the
 * ledger in the same transaction as each movement. Rebuildable from the ledger.
 *
 * @property int $id
 * @property int $variant_id
 * @property int $location_id
 * @property int|null $lot_id
 * @property int $lot_key
 * @property string $on_hand
 * @property string $reserved
 * @property string|null $average_cost
 * @property-read Variant $variant
 * @property-read Lot|null $lot
 * @property-read Location $location
 */
class StockLevel extends InventoryModel
{
    protected string $baseTable = 'stock_levels';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'lot_key' => 'integer',
            'on_hand' => 'decimal:6',
            'reserved' => 'decimal:6',
            'average_cost' => 'decimal:6',
        ];
    }

    public function available(): Quantity
    {
        return Quantity::of($this->on_hand)->minus($this->reserved);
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
}
