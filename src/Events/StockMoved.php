<?php

namespace Eloysium\Inventory\Events;

use Eloysium\Inventory\Ledger\PostedBatch;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class StockMoved implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly PostedBatch $posted) {}
}
