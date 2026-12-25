<?php

namespace Eloysium\Inventory\Ledger;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Events\MovementBatchReversed;
use Eloysium\Inventory\Exceptions\MovementAlreadyReversed;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Support\Quantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Posts mirrored movements at the original costs (spec §5.4). Internal: used
 * by ReverseMovementBatch and the document Actions, which lock the source
 * document first (lock order: document, then batch).
 */
final class BatchReverser
{
    public function __construct(private readonly StockLedger $ledger) {}

    public function reverse(StockMovementBatch $batch, ?string $reason = null, ?Model $source = null): PostedBatch
    {
        if ($batch->type === MovementType::Reversal) {
            throw MovementAlreadyReversed::cannotReverseReversal($batch->ulid);
        }

        $model = Inventory::model('stock_movement_batch', StockMovementBatch::class);

        try {
            return DB::transaction(function () use ($batch, $reason, $source, $model): PostedBatch {
                $model::query()->whereKey($batch->id)->lockForUpdate()->first();

                if ($model::query()->where('reverses_batch_id', $batch->id)->exists()) {
                    throw MovementAlreadyReversed::batch($batch->ulid);
                }

                $lines = [];

                // Last line first: a line may have used stock an earlier line brought in.

                foreach ($batch->movements()->with(['variant.product.baseUnit', 'fromLocation', 'toLocation', 'source', 'lot', 'stockUnit'])->orderByDesc('id')->get() as $movement) {
                    $lines[] = new PlannedMovement(
                        variant: $movement->variant,
                        from: $movement->toLocation,
                        to: $movement->fromLocation,
                        quantity: Quantity::of($movement->quantity),
                        presetTotalCost: BigDecimal::of($movement->total_cost),
                        reversesId: $movement->id,
                        source: $movement->source_type !== null ? $movement->source : null,
                        lot: $movement->lot,
                        unit: $movement->stockUnit,
                    );
                }

                $posted = $this->ledger->post(new MovementBatch(
                    MovementType::Reversal,
                    $lines,
                    new PostingOptions(reason: $reason, source: $source ?? ($batch->source_type !== null ? $batch->source : null)),
                    reversesBatchId: $batch->id,
                ));

                event(new MovementBatchReversed($batch, $posted->batch));

                return $posted;
            });
        } catch (UniqueConstraintViolationException) {
            throw MovementAlreadyReversed::batch($batch->ulid);
        }
    }
}
