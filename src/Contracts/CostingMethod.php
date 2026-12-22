<?php

namespace Eloysium\Inventory\Contracts;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Ledger\LedgerContext;
use Eloysium\Inventory\Ledger\PlannedMovement;

interface CostingMethod
{
    /**
     * Return the line's total cost and update any costing state (averages,
     * layers) in the context. Called under the posting's row locks, in line
     * order, before the line's quantity is applied to the context.
     */
    public function cost(PlannedMovement $line, LedgerContext $context): BigDecimal;
}
