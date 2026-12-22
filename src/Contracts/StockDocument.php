<?php

namespace Eloysium\Inventory\Contracts;

use Eloysium\Inventory\Models\StockMovementBatch;

/**
 * A document whose postings can be reversed (adjustments, transfers, counts, module documents).
 * ReverseMovementBatch calls these when it reverses a batch sourced from the document,
 * with the document row locked.
 */
interface StockDocument
{
    /** Throw an InventoryException to refuse reversing this batch on its own. */
    public function assertReversible(StockMovementBatch $batch): void;

    public function markReversed(StockMovementBatch $original, StockMovementBatch $reversal): void;
}
