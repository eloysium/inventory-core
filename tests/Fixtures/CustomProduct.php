<?php

namespace Eloysium\Inventory\Tests\Fixtures;

use Eloysium\Inventory\Models\Product;

class CustomProduct extends Product
{
    public function shout(): string
    {
        return strtoupper($this->name);
    }
}
