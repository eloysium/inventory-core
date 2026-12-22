<?php

namespace Eloysium\Inventory\Exceptions;

class IdempotencyKeyConflict extends InventoryException
{
    public function errorCode(): string
    {
        return 'idempotency_key_conflict';
    }

    public static function forKey(string $key): self
    {
        return self::make("Idempotency key [{$key}] was already used for a different request.", ["key" => $key]);
    }
}
