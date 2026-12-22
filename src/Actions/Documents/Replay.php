<?php

namespace Eloysium\Inventory\Actions\Documents;

use Closure;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Models\StockMovementBatch;

/**
 * Recognizes a retried document action: the document already moved on, and
 * the batch it recorded was posted with this request's idempotency key.
 *
 * @internal
 */
final class Replay
{
    /**
     * @param  Closure(): MovementBatch  $rebuild  The batch this request would post, to compare payloads.
     * @param  string|null  $documentKey  The key the document stored for a step that posted no batch.
     *
     * @throws IdempotencyKeyConflict when the key matches but the request differs
     */
    public static function matches(?int $batchId, PostingOptions $options, Closure $rebuild, ?string $documentKey = null): bool
    {
        $key = $options->idempotencyKey;

        if ($key === null) {
            return false;
        }

        // The step moved nothing (nothing received, no count differences): the stored key is all there is.
        if ($batchId === null) {
            return $documentKey === $key;
        }

        // Locking read: under REPEATABLE READ a plain read could miss a batch committed after our snapshot.
        $batch = Inventory::model('stock_movement_batch', StockMovementBatch::class)::query()
            ->whereKey($batchId)->sharedLock()->first();

        if ($batch === null || $batch->idempotency_key !== $key) {
            return false;
        }

        if ($batch->payload_hash !== $rebuild()->payloadHash()) {
            throw IdempotencyKeyConflict::forKey($key);
        }

        return true;
    }
}
