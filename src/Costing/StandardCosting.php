<?php

namespace Eloysium\Inventory\Costing;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Contracts\CostingMethod;
use Eloysium\Inventory\Ledger\LedgerContext;
use Eloysium\Inventory\Ledger\PlannedMovement;

/**
 * Every line costs quantity x the variant's standard cost.
 */
final class StandardCosting implements CostingMethod
{
    public function cost(PlannedMovement $line, LedgerContext $context): BigDecimal
    {
        if ($line->presetTotalCost !== null) {
            return Costs::round($line->presetTotalCost);
        }

        $standard = BigDecimal::of($context->variant($line->variant->id)->standard_cost ?? '0');

        return Costs::round($line->quantity->toBigDecimal()->multipliedBy($standard));
    }
}
