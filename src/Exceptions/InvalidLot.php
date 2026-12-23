<?php

namespace Eloysium\Inventory\Exceptions;

class InvalidLot extends InventoryException
{
    public function errorCode(): string
    {
        return 'invalid_lot';
    }

    public static function notBatchTracked(string $sku): self
    {
        return self::make("[{$sku}] is not batch-tracked, so it takes no lot.", ['sku' => $sku]);
    }

    public static function notOfVariant(string $code, string $sku): self
    {
        return self::make("Lot [{$code}] does not belong to [{$sku}].", ['lot' => $code, 'sku' => $sku]);
    }

    public static function unknown(string $ref, string $sku): self
    {
        return self::make("[{$sku}] has no lot [{$ref}].", ['lot' => $ref, 'sku' => $sku]);
    }

    public static function duplicateCode(string $code, string $sku): self
    {
        return self::make("[{$sku}] already has a lot [{$code}].", ['lot' => $code, 'sku' => $sku]);
    }

    public static function differs(string $code, string $field): self
    {
        return self::make("Lot [{$code}] already exists with a different {$field}.", ['lot' => $code, 'field' => $field]);
    }

    public static function invalidCode(string $code, int $max): self
    {
        return self::make("Lot code [{$code}] must be 1 to {$max} characters.", ['lot' => $code, 'max' => $max]);
    }

    public static function invalidDate(string $value): self
    {
        return self::make("[{$value}] is not a valid date.", ['value' => $value]);
    }

    public static function expiresBeforeManufactured(string $code): self
    {
        return self::make("Lot [{$code}] cannot expire before it was manufactured.", ['lot' => $code]);
    }
}
