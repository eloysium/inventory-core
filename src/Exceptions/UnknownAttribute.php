<?php

namespace Eloysium\Inventory\Exceptions;

class UnknownAttribute extends InventoryException
{
    public function errorCode(): string
    {
        return 'unknown_attribute';
    }

    public static function for(string $entity, string $attribute): self
    {
        return self::make("Attribute [{$attribute}] cannot be updated on [{$entity}].", ['entity' => $entity, 'attribute' => $attribute]);
    }
}
