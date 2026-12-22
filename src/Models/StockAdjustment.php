<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Concerns\HasCustomFields;
use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Contracts\StockDocument;
use Eloysium\Inventory\Enums\DocumentStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A stock correction document: draft -> posted -> reversed, or draft -> cancelled.
 *
 * @property int $id
 * @property string $ulid
 * @property string $number
 * @property int $location_id
 * @property string|null $reason
 * @property string|null $notes
 * @property DocumentStatus $status
 * @property int|null $batch_id
 * @property int|null $reversal_batch_id
 * @property Carbon|null $posted_at
 * @property string|null $posted_by
 * @property-read Location $location
 * @property-read \Illuminate\Database\Eloquent\Collection<int, StockAdjustmentLine> $lines
 */
class StockAdjustment extends InventoryModel implements StockDocument
{
    use HasCustomFields;
    use HasPublicUlid;

    protected string $baseTable = 'stock_adjustments';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return ['status' => DocumentStatus::class, 'posted_at' => 'datetime'];
    }

    public static function customFieldEntity(): string
    {
        return 'stock_adjustment';
    }

    /** @return HasMany<StockAdjustmentLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(Inventory::model('stock_adjustment_line', StockAdjustmentLine::class), 'adjustment_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('location', Location::class), 'location_id');
    }

    /** @return BelongsTo<StockMovementBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('stock_movement_batch', StockMovementBatch::class), 'batch_id');
    }

    public function assertReversible(StockMovementBatch $batch): void
    {
        if ($this->status !== DocumentStatus::Posted) {
            throw DocumentStateInvalid::expected($this->number, 'posted', $this->status->value);
        }
    }

    public function markReversed(StockMovementBatch $original, StockMovementBatch $reversal): void
    {
        $this->status = DocumentStatus::Reversed;
        $this->reversal_batch_id = $reversal->id;
        $this->save();
    }
}
