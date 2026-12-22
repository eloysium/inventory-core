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

    public static function wholeDocument(string $document, string $use): self
    {
        return self::make("[{$document}] can only be reversed as a whole; use {$use}.", ['document' => $document, 'use' => $use]);
    }

    public static function lineNotOnDocument(string $document, int $lineId): self
    {
        return self::make("Line [{$lineId}] does not belong to [{$document}].", ['document' => $document, 'line_id' => $lineId]);
    }

    public static function featureDisabled(string $feature): self
    {
        return self::make("This action requires inventory.features.{$feature} to be enabled.", ['feature' => $feature]);
    }
}
