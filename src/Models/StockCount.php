<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Concerns\HasCustomFields;
use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Contracts\StockDocument;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A stocktake or cycle count of a location subtree (spec §4.3).
 *
 * @property int $id
 * @property string $ulid
 * @property string $number
 * @property int $location_id
 * @property StockCountStatus $status
 * @property bool $freeze_location
 * @property string|null $reason
 * @property string|null $notes
 * @property string|null $last_idempotency_key
 * @property int|null $batch_id
 * @property int|null $reversal_batch_id
 * @property Carbon|null $started_at
 * @property Carbon|null $posted_at
 * @property string|null $posted_by
 * @property-read Location $location
 * @property-read StockMovementBatch|null $batch
 * @property-read \Illuminate\Database\Eloquent\Collection<int, StockCountLine> $lines
 */
class StockCount extends InventoryModel implements StockDocument
{
    use HasCustomFields;
    use HasPublicUlid;

    protected string $baseTable = 'stock_counts';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return [
            'status' => StockCountStatus::class,
            'freeze_location' => 'boolean',
            'started_at' => 'datetime',
            'posted_at' => 'datetime',
        ];
    }

    public static function customFieldEntity(): string
    {
        return 'stock_count';
    }

    /** @return HasMany<StockCountLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(Inventory::model('stock_count_line', StockCountLine::class), 'count_id');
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
        if ($this->status !== StockCountStatus::Posted) {
            throw DocumentStateInvalid::expected($this->number, 'posted', $this->status->value);
        }
    }

    public function markReversed(StockMovementBatch $original, StockMovementBatch $reversal): void
    {
        $this->status = StockCountStatus::Reversed;
        $this->reversal_batch_id = $reversal->id;
        $this->save();
    }
}
