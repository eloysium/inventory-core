<?php

namespace Eloysium\Inventory\Exceptions;

class InsufficientStock extends InventoryException
{
    public function errorCode(): string
    {
        return 'insufficient_stock';
    }

    public static function at(string $sku, string $location, string $onHand): self
    {
        return self::make("Not enough stock of [{$sku}] at [{$location}]: the move would leave {$onHand}.", ["sku" => $sku, "location" => $location, "resulting_on_hand" => $onHand]);
    }
}
