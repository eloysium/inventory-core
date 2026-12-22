<?php

namespace Eloysium\Inventory\Events;

use Eloysium\Inventory\Models\StockAdjustment;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class AdjustmentPosted implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly StockAdjustment $adjustment) {}
}
