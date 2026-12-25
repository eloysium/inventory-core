<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Concerns\Immutable;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * A ledger line: moves `quantity` base units from one location to another.
 * Append-only; corrections are reversal movements.
 *
 * @property int $id
 * @property string $ulid
 * @property int $batch_id
 * @property MovementType $type
 * @property int $variant_id
 * @property int $from_location_id
 * @property int $to_location_id
 * @property string $quantity
 * @property int|null $lot_id
 * @property int|null $stock_unit_id
 * @property string $total_cost
 * @property string $unit_cost
 * @property string|null $source_type
 * @property int|null $source_id
 * @property int|null $reverses_id
 * @property string|null $reason
 * @property string|null $notes
 * @property array<string, mixed>|null $meta
 * @property Carbon $occurred_at
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property-read Variant $variant
 * @property-read Lot|null $lot
 * @property-read StockUnit|null $stockUnit
 * @property-read Location $fromLocation
 * @property-read Location $toLocation
 * @property-read StockMovementBatch $batch
 */
class StockMovement extends InventoryModel
{
    use HasPublicUlid;
    use Immutable;

    public const UPDATED_AT = null;

    protected string $baseTable = 'stock_movements';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return [
            'type' => MovementType::class,
            'quantity' => 'decimal:6',
            'total_cost' => 'decimal:6',
            'unit_cost' => 'decimal:6',
            'meta' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<StockMovementBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('stock_movement_batch', StockMovementBatch::class), 'batch_id');
    }

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('variant', Variant::class), 'variant_id')->withTrashed();
    }

    /** @return BelongsTo<Location, $this> */
    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('location', Location::class), 'from_location_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('location', Location::class), 'to_location_id');
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('stock_movement', self::class), 'reverses_id');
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
