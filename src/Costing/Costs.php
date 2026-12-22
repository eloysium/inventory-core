<?php

namespace Eloysium\Inventory\Costing;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Support\Rounding;

final class Costs
{
    /** @return int<0, max> */
    public static function scale(): int
    {
        return max(0, (int) config('inventory.costing.cost_precision', 6));
    }

    public static function round(BigDecimal $value): BigDecimal
    {
        return $value->toScale(self::scale(), Rounding::halfUp());
    }

    public static function divide(BigDecimal $value, BigDecimal $by): BigDecimal
    {
        return $value->dividedBy($by, self::scale(), Rounding::halfUp());
    }
}
