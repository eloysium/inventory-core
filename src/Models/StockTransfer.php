<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Concerns\HasCustomFields;
use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Contracts\StockDocument;
use Eloysium\Inventory\Enums\TransferResolution;
use Eloysium\Inventory\Enums\TransferStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Moves stock between two locations, in one step or via Transit (spec §4.3).
 *
 * @property int $id
 * @property string $ulid
 * @property string $number
 * @property int $from_location_id
 * @property int $to_location_id
 * @property TransferStatus $status
 * @property int|null $ship_batch_id
 * @property int|null $receive_batch_id
 * @property int|null $resolve_batch_id
 * @property TransferResolution|null $resolution
 * @property string|null $reason
 * @property string|null $notes
 * @property string|null $last_idempotency_key
 * @property Carbon|null $shipped_at
 * @property Carbon|null $received_at
 * @property-read Location $fromLocation
 * @property-read Location $toLocation
 * @property-read \Illuminate\Database\Eloquent\Collection<int, StockTransferLine> $lines
 */
class StockTransfer extends InventoryModel implements StockDocument
{
    use HasCustomFields;
    use HasPublicUlid;

    protected string $baseTable = 'stock_transfers';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return [
            'status' => TransferStatus::class,
            'resolution' => TransferResolution::class,
            'shipped_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    public static function customFieldEntity(): string
    {
        return 'stock_transfer';
    }

    /** @return HasMany<StockTransferLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(Inventory::model('stock_transfer_line', StockTransferLine::class), 'transfer_id');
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

    /** A transfer's batches depend on each other: reverse it with ReverseTransfer or CancelTransfer. */
    public function assertReversible(StockMovementBatch $batch): void
    {
        throw DocumentStateInvalid::wholeDocument($this->number, 'ReverseTransfer or CancelTransfer');
    }

    public function markReversed(StockMovementBatch $original, StockMovementBatch $reversal): void
    {
        // Status changes are made by ReverseTransfer and CancelTransfer.
    }
}
