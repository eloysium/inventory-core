<?php

namespace Eloysium\Inventory\Support;

use Brick\Math\BigDecimal;

final class Decimals
{
    /**
     * A decimal read from the database. SQLite returns sums as floats; every driver ends at the ledger scale.
     *
     * @param  int<0, max>  $scale
     */
    public static function fromDatabase(mixed $value, int $scale = Quantity::SCALE): BigDecimal
    {
        if ($value === null) {
            return BigDecimal::zero()->toScale($scale);
        }

        $string = is_float($value) ? sprintf('%.'.$scale.'F', $value) : (string) $value;

        return BigDecimal::of($string)->toScale($scale, Rounding::halfUp());
    }
}
