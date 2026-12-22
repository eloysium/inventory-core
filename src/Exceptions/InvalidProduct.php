<?php

namespace Eloysium\Inventory\Exceptions;

class InvalidProduct extends InventoryException
{
    public function errorCode(): string
    {
        return 'invalid_product';
    }

    public static function featureDisabled(string $trackingType, string $feature): self
    {
        return self::make("Tracking type [{$trackingType}] requires inventory.features.{$feature} to be enabled.", ["tracking_type" => $trackingType, "feature" => $feature]);
    }

    public static function cannotArchiveDefaultVariant(string $sku): self
    {
        return self::make("Variant [{$sku}] is the product default. Make another variant the default first.", ["sku" => $sku]);
    }

    public static function variantNotOfProduct(): self
    {
        return self::make("The variant does not belong to this product.");
    }

    public static function invalidCode(string $what, string $value, int $max): self
    {
        return self::make("{$what} [{$value}] must be 1 to {$max} characters.", ["field" => $what, "value" => $value, "max" => $max]);
    }

    public static function duplicateSku(string $sku): self
    {
        return self::make("SKU [{$sku}] is already in use.", ["sku" => $sku]);
    }


    public static function unknownVariant(string $ref): self
    {
        return self::make("No variant matches [{$ref}].", ['variant' => $ref]);
    }

    public static function hasStock(string $sku): self
    {
        return self::make("[{$sku}] still holds stock (in transit included); move or adjust it out before deactivating or archiving.", ['sku' => $sku]);
    }
}
