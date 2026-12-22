<?php

namespace Eloysium\Inventory\Events;

use Eloysium\Inventory\Models\StockTransfer;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class TransferReceived implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly StockTransfer $transfer) {}
}
