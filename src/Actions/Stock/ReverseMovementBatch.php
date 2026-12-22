<?php

namespace Eloysium\Inventory\Actions\Stock;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Contracts\StockDocument;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Events\MovementBatchReversed;
use Eloysium\Inventory\Exceptions\MovementAlreadyReversed;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\PostedBatch;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Support\Quantity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Posts mirrored movements at the original costs (spec §5.4). The original
 * rows are never touched. A batch can be reversed once; reversals cannot be reversed.
 */
final class ReverseMovementBatch
{
    public function __construct(private readonly StockLedger $ledger) {}

    public function __invoke(StockMovementBatch $batch, ?string $reason = null): PostedBatch
    {
        if ($batch->type === MovementType::Reversal) {
            throw MovementAlreadyReversed::cannotReverseReversal($batch->ulid);
        }

        $model = Inventory::model('stock_movement_batch', StockMovementBatch::class);

        try {
            return DB::transaction(function () use ($batch, $reason, $model): PostedBatch {
                // Lock order: the source document, then the batch (spec §5.1). PostAdjustment
                // locks the document before reading its batch; the reverse order could deadlock.
                $source = $batch->source_type !== null
                    ? $batch->source()->lockForUpdate()->first()
                    : null;

                $model::query()->whereKey($batch->id)->lockForUpdate()->first();

                if ($model::query()->where('reverses_batch_id', $batch->id)->exists()) {
                    throw MovementAlreadyReversed::batch($batch->ulid);
                }

                $lines = [];

                foreach ($batch->movements()->with(['variant.product.baseUnit', 'fromLocation', 'toLocation'])->orderBy('id')->get() as $movement) {
                    $lines[] = new PlannedMovement(
                        variant: $movement->variant,
                        from: $movement->toLocation,
                        to: $movement->fromLocation,
                        quantity: Quantity::of($movement->quantity),
                        presetTotalCost: BigDecimal::of($movement->total_cost),
                        reversesId: $movement->id,
                    );
                }

                $posted = $this->ledger->post(new MovementBatch(
                    MovementType::Reversal,
                    $lines,
                    new PostingOptions(reason: $reason, source: $source),
                    reversesBatchId: $batch->id,
                ));

                if ($source instanceof StockDocument) {
                    $source->markReversed($batch, $posted->batch);
                }

                event(new MovementBatchReversed($batch, $posted->batch));

                return $posted;
            });
        } catch (UniqueConstraintViolationException) {
            throw MovementAlreadyReversed::batch($batch->ulid);
        }
    }
}
