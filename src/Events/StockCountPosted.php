<?php

namespace Eloysium\Inventory\Events;

use Eloysium\Inventory\Models\StockCount;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class StockCountPosted implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly StockCount $count) {}
}
