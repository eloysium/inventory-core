<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $transfer_id
 * @property int $variant_id
 * @property int|null $lot_id
 * @property int|null $stock_unit_id
 * @property string $quantity
 * @property string $quantity_received
 * @property string $quantity_resolved
 * @property-read Variant $variant
 * @property-read Lot|null $lot
 * @property-read StockUnit|null $stockUnit
 * @property-read StockTransfer $transfer
 */
class StockTransferLine extends InventoryModel
{
    protected string $baseTable = 'stock_transfer_lines';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:6', 'quantity_received' => 'decimal:6', 'quantity_resolved' => 'decimal:6'];
    }

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('variant', Variant::class), 'variant_id')->withTrashed();
    }

    /** @return BelongsTo<StockTransfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('stock_transfer', StockTransfer::class), 'transfer_id');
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
