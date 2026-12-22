<?php

namespace Eloysium\Inventory\Support;

use Brick\Math\RoundingMode;

/**
 * brick/math renamed its RoundingMode cases in 1.0 (HALF_UP -> HalfUp).
 * Laravel 12 pins brick/math < 0.15, so both spellings must work.
 */
final class Rounding
{
    public static function halfUp(): RoundingMode
    {
        return self::resolve('HalfUp', 'HALF_UP');
    }

    public static function down(): RoundingMode
    {
        return self::resolve('Down', 'DOWN');
    }

    private static function resolve(string $modern, string $legacy): RoundingMode
    {
        $name = defined(RoundingMode::class.'::'.$modern) ? $modern : $legacy;

        /** @var RoundingMode */
        return constant(RoundingMode::class.'::'.$name);
    }
}
