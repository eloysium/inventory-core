<?php

namespace Eloysium\Inventory\Exceptions;

class InsufficientAvailableStock extends InventoryException
{
    public function errorCode(): string
    {
        return 'insufficient_available_stock';
    }

    public static function at(string $sku, string $location, string $available): self
    {
        return self::make("Not enough unreserved stock of [{$sku}] at [{$location}]: available would be {$available}.", ["sku" => $sku, "location" => $location, "resulting_available" => $available]);
    }
}
