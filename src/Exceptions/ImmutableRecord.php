<?php

namespace Eloysium\Inventory\Exceptions;

class ImmutableRecord extends InventoryException
{
    public function errorCode(): string
    {
        return 'immutable_record';
    }

    public static function for(string $class): self
    {
        return self::make("[{$class}] records are append-only. Post a reversal instead.", ['model' => $class]);
    }
}
