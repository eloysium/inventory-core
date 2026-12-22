<?php

namespace Eloysium\Inventory\Enums;

enum ProductType: string
{
    case Stockable = 'stockable';
    case Consumable = 'consumable';
    case Service = 'service';

    public function touchesLedger(): bool
    {
        return $this === self::Stockable;
    }
}
