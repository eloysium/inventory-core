<?php

namespace Eloysium\Inventory\Exceptions;

class InvalidMovement extends InventoryException
{
    public function errorCode(): string
    {
        return 'invalid_movement';
    }

    public static function nonStockable(string $sku): self
    {
        return self::make("[{$sku}] is not a stockable, active product.", ["sku" => $sku]);
    }

    public static function lotRequired(string $sku): self
    {
        return self::make("[{$sku}] is batch-tracked; every movement needs a lot.", ["sku" => $sku]);
    }

    public static function serialRequired(string $sku): self
    {
        return self::make("[{$sku}] is serial-tracked; every movement needs a serial unit.", ["sku" => $sku]);
    }

    public static function trackingTypeChanged(string $sku): self
    {
        return self::make("The tracking type of [{$sku}] changed in the meantime; reload the product and try again.", ['sku' => $sku]);
    }

    public static function sameLocation(): self
    {
        return self::make("A movement must go between two different locations.");
    }

    public static function noProjectedSide(): self
    {
        return self::make("A movement must start or end at a physical or transit location.");
    }

    public static function locationNotAccepting(string $location): self
    {
        return self::make("Location [{$location}] is inactive or does not accept stock.", ["location" => $location]);
    }

    public static function wrongLocationUsage(string $location, string $expected): self
    {
        return self::make("Location [{$location}] must be a {$expected} location for this movement.", ["location" => $location, "expected" => $expected]);
    }

    public static function backdatingDisabled(): self
    {
        return self::make("Backdated movements are disabled (inventory.stock.allow_backdating).");
    }

    public static function beforeLockDate(string $lockDate): self
    {
        return self::make("Movements on or before the lock date {$lockDate} are not allowed.", ["lock_date" => $lockDate]);
    }

    public static function inFuture(): self
    {
        return self::make("Movements cannot be dated in the future.");
    }

    public static function emptyBatch(): self
    {
        return self::make("A posting needs at least one line.");
    }


    public static function locationFrozen(string $location, string $count): self
    {
        return self::make("Location [{$location}] is frozen by stock count [{$count}] until counting ends.", ['location' => $location, 'count' => $count]);
    }
}
