<?php

namespace Eloysium\Inventory\Events;

use Eloysium\Inventory\Models\StockMovementBatch;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class MovementBatchReversed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly StockMovementBatch $original,
        public readonly StockMovementBatch $reversal,
    ) {}
}
