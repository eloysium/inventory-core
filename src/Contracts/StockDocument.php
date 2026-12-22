<?php

namespace Eloysium\Inventory\Contracts;

use Eloysium\Inventory\Models\StockMovementBatch;

/**
 * A document whose postings can be reversed (adjustments, transfers, module documents).
 * ReverseMovementBatch calls this when it reverses a batch sourced from the document.
 */
interface StockDocument
{
    public function markReversed(StockMovementBatch $original, StockMovementBatch $reversal): void;
}
