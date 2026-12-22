<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Concerns\Immutable;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One posting: the movements a single Action created. Append-only.
 *
 * @property int $id
 * @property string $ulid
 * @property string|null $idempotency_key
 * @property string|null $payload_hash
 * @property MovementType $type
 * @property string|null $source_type
 * @property int|null $source_id
 * @property int|null $reverses_batch_id
 * @property string|null $reason
 * @property string|null $created_by
 * @property Carbon|null $created_at
 */
class StockMovementBatch extends InventoryModel
{
    use HasPublicUlid;
    use Immutable;

    public const UPDATED_AT = null;

    protected string $baseTable = 'stock_movement_batches';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return ['type' => MovementType::class];
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(Inventory::model('stock_movement', StockMovement::class), 'batch_id');
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<StockMovementBatch, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('stock_movement_batch', self::class), 'reverses_batch_id');
    }

    /** @return HasOne<StockMovementBatch, $this> */
    public function reversal(): HasOne
    {
        return $this->hasOne(Inventory::model('stock_movement_batch', self::class), 'reverses_batch_id');
    }
}
