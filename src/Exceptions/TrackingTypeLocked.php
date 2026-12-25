<?php

namespace Eloysium\Inventory\Exceptions;

class TrackingTypeLocked extends InventoryException
{
    public function errorCode(): string
    {
        return 'tracking_type_locked';
    }

    public static function forProduct(string $name): self
    {
        return self::make("[{$name}] already has stock movements, lots or serial units; its tracking type can no longer change.", ["product" => $name]);
    }
}
