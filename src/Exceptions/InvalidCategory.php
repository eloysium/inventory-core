<?php

namespace Eloysium\Inventory\Exceptions;

class InvalidCategory extends InventoryException
{
    public function errorCode(): string
    {
        return 'invalid_category';
    }

    public static function tooDeep(int $max): self
    {
        return self::make("Categories may be nested at most {$max} levels deep.", ["max_depth" => $max]);
    }

    public static function cycle(): self
    {
        return self::make("A category cannot be moved under itself or one of its descendants.");
    }
}
