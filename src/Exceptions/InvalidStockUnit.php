<?php

namespace Eloysium\Inventory\Exceptions;

class InvalidStockUnit extends InventoryException
{
    public function errorCode(): string
    {
        return 'invalid_stock_unit';
    }

    public static function notSerialTracked(string $sku): self
    {
        return self::make("[{$sku}] is not serial-tracked, so it takes no serial units.", ['sku' => $sku]);
    }

    public static function notOfVariant(string $serial, string $sku): self
    {
        return self::make("Serial [{$serial}] does not belong to [{$sku}].", ['serial' => $serial, 'sku' => $sku]);
    }

    public static function unknown(string $ref, string $sku): self
    {
        return self::make("[{$sku}] has no serial [{$ref}].", ['serial' => $ref, 'sku' => $sku]);
    }

    public static function duplicateSerial(string $serial, string $sku): self
    {
        return self::make("[{$sku}] already has a serial [{$serial}].", ['serial' => $serial, 'sku' => $sku]);
    }

    public static function repeated(string $serial): self
    {
        return self::make("Serial [{$serial}] is listed more than once.", ['serial' => $serial]);
    }

    public static function invalidSerial(string $serial, int $max): self
    {
        return self::make("Serial number [{$serial}] must be 1 to {$max} characters.", ['serial' => $serial, 'max' => $max]);
    }

    public static function differentLot(string $serial): self
    {
        return self::make("Serial [{$serial}] already exists with a different lot.", ['serial' => $serial]);
    }

    public static function quantityMismatch(string $sku, string $quantity, int $units): self
    {
        return self::make("Quantity [{$quantity}] of [{$sku}] does not match the {$units} serial unit(s) given.", ['sku' => $sku, 'quantity' => $quantity, 'units' => $units]);
    }

    public static function oneUnitPerLine(string $serial, string $quantity): self
    {
        return self::make("A line holds one serial unit: quantity [{$quantity}] is not possible for [{$serial}].", ['serial' => $serial, 'quantity' => $quantity]);
    }

    /** @param  list<array{sku: string, serial: string, location: string}>  $units  Where the system has each one. */
    public static function outsideCount(string $count, array $units): self
    {
        $list = implode(', ', array_map(fn (array $u) => "[{$u['serial']}] of [{$u['sku']}] at [{$u['location']}]", $units));

        return self::make("[{$count}] found serials the system has outside the counted location: {$list}. Transfer them first, then post the count.", ['count' => $count, 'units' => $units]);
    }

    public static function reserved(string $serial): self
    {
        return self::make("Serial [{$serial}] is reserved and can only move between physical locations.", ['serial' => $serial]);
    }

    public static function movedSince(string $serial): self
    {
        return self::make("Serial [{$serial}] has moved again since; reverse its later movements first.", ['serial' => $serial]);
    }
}
