<?php

namespace Eloysium\Inventory\Exceptions;

class InvalidQuantity extends InventoryException
{
    public function errorCode(): string
    {
        return 'invalid_quantity';
    }

    public static function notNumeric(string $value): self
    {
        return self::make("[{$value}] is not a valid quantity.", ["value" => $value]);
    }

    public static function floatGiven(): self
    {
        return self::make("Quantities must be given as strings or integers, never floats.");
    }

    public static function tooPrecise(string $value, int $precision): self
    {
        return self::make("Quantity [{$value}] has more than {$precision} decimal places.", ["value" => $value, "precision" => $precision]);
    }

    public static function notPositive(string $value): self
    {
        return self::make("Quantity [{$value}] must be greater than zero.", ["value" => $value]);
    }

    public static function exceeds(string $value, string $limit): self
    {
        return self::make("Quantity [{$value}] exceeds the allowed [{$limit}].", ['value' => $value, 'limit' => $limit]);
    }
}
