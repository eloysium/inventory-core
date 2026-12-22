<?php

namespace Eloysium\Inventory\Enums;

enum TrackingType: string
{
    case Quantity = 'quantity';
    case Batch = 'batch';
    case Serial = 'serial';

    /** Config feature that must be enabled to use this tracking type. */
    public function requiredFeature(): ?string
    {
        return match ($this) {
            self::Quantity => null,
            self::Batch => 'lots',
            self::Serial => 'serials',
        };
    }
}
