<?php

namespace Eloysium\Inventory\Exceptions;

class DocumentStateInvalid extends InventoryException
{
    public function errorCode(): string
    {
        return 'document_state_invalid';
    }

    public static function expected(string $document, string $expected, string $actual): self
    {
        return self::make("[{$document}] must be {$expected} for this action; it is {$actual}.", ["document" => $document, "expected" => $expected, "actual" => $actual]);
    }

    public static function empty(string $document): self
    {
        return self::make("[{$document}] has no lines.", ["document" => $document]);
    }
}
