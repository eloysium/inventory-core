<?php

namespace Eloysium\Inventory\Exceptions;

class SerialNotAtLocation extends InventoryException
{
    public function errorCode(): string
    {
        return 'serial_not_at_location';
    }

    public static function at(string $serial, string $sku, string $expected, ?string $actual): self
    {
        $where = $actual === null ? 'not in stock' : "at [{$actual}]";

        return self::make("Serial [{$serial}] of [{$sku}] is {$where}, not at [{$expected}].", ['serial' => $serial, 'sku' => $sku, 'expected' => $expected, 'actual' => $actual]);
    }

    public static function alreadyInStock(string $serial, string $sku, string $location): self
    {
        return self::make("Serial [{$serial}] of [{$sku}] is already in stock at [{$location}].", ['serial' => $serial, 'sku' => $sku, 'actual' => $location]);
    }
}
