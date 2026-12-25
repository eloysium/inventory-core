<?php

namespace Eloysium\Inventory\Actions\Stock;

use Eloysium\Inventory\Contracts\StockDocument;
use Eloysium\Inventory\Exceptions\MovementAlreadyReversed;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Ledger\BatchReverser;
use Eloysium\Inventory\Ledger\PostedBatch;
use Eloysium\Inventory\Models\StockMovementBatch;
use Illuminate\Support\Facades\DB;

/**
 * Reverses one posting at its original costs (spec §5.4). The original rows
 * are never touched. A batch can be reversed once; reversals cannot be
 * reversed. When the batch came from a document, the document decides whether
 * the batch may be reversed on its own and records the reversal.
 */
final class ReverseMovementBatch
{
    /** Checking serial units takes index gap locks on MySQL, which can deadlock with a neighbouring reversal. */
    private const ATTEMPTS = 3;

    public function __construct(private readonly BatchReverser $reverser) {}

    public function __invoke(StockMovementBatch $batch, ?string $reason = null): PostedBatch
    {
        if ($batch->type === MovementType::Reversal) {
            throw MovementAlreadyReversed::cannotReverseReversal($batch->ulid);
        }

        return DB::transaction(function () use ($batch, $reason): PostedBatch {
            // Lock order: the source document, then the batch (spec §5.1).
            $source = $batch->source_type !== null
                ? $batch->source()->lockForUpdate()->first()
                : null;

            // The precise error first; BatchReverser re-checks under the batch lock.
            if ($batch->reversal()->exists()) {
                throw MovementAlreadyReversed::batch($batch->ulid);
            }

            if ($source instanceof StockDocument) {
                $source->assertReversible($batch);
            }

            $posted = $this->reverser->reverse($batch, $reason, $source);

            if ($source instanceof StockDocument) {
                $source->markReversed($batch, $posted->batch);
            }

            return $posted;
        }, self::ATTEMPTS);
    }
}
