<?php

namespace Eloysium\Inventory\Ledger;

use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockMovementBatch;
use Illuminate\Support\Collection;

/**
 * Result of a posting. $replayed is true when an idempotency key matched an
 * earlier identical request and nothing new was written.
 */
final readonly class PostedBatch
{
    /** @param Collection<int, StockMovement> $movements */
    public function __construct(
        public StockMovementBatch $batch,
        public Collection $movements,
        public bool $replayed = false,
    ) {}
}
