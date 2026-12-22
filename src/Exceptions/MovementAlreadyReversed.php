<?php

namespace Eloysium\Inventory\Exceptions;

class MovementAlreadyReversed extends InventoryException
{
    public function errorCode(): string
    {
        return 'movement_already_reversed';
    }

    public static function batch(string $ulid): self
    {
        return self::make("Posting [{$ulid}] has already been reversed.", ["batch" => $ulid]);
    }

    public static function cannotReverseReversal(string $ulid): self
    {
        return self::make("Posting [{$ulid}] is itself a reversal and cannot be reversed.", ["batch" => $ulid]);
    }
}
