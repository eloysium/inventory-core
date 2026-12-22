<?php

namespace Eloysium\Inventory\Events;

use Eloysium\Inventory\Models\StockTransfer;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final class TransferShipped implements ShouldDispatchAfterCommit
{
    public function __construct(public readonly StockTransfer $transfer) {}
}
