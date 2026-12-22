<?php

namespace Eloysium\Inventory\Exceptions;

class InvalidUnitConversion extends InventoryException
{
    public function errorCode(): string
    {
        return 'invalid_unit_conversion';
    }

    public static function between(string $from, string $to): self
    {
        return self::make("Cannot convert [{$from}] to [{$to}] for this product.", ["from" => $from, "to" => $to]);
    }

    public static function unknownUnit(string $unit): self
    {
        return self::make("Unknown unit of measure [{$unit}].", ["unit" => $unit]);
    }
}
