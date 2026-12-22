<?php

namespace Eloysium\Inventory\Exceptions;

class InvalidConfiguration extends InventoryException
{
    public function errorCode(): string
    {
        return 'invalid_configuration';
    }

    public static function unknownModel(string $key): self
    {
        return self::make("No inventory model is configured for [{$key}].", ["key" => $key]);
    }

    public static function missing(string $key): self
    {
        return self::make("Inventory configuration [{$key}] is missing or invalid.", ["key" => $key]);
    }

    public static function invalidGuard(string $class): self
    {
        return self::make("[{$class}] is tagged as a movement guard but does not implement MovementGuard.", ['class' => $class]);
    }
}
