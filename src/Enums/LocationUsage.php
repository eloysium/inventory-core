<?php

namespace Eloysium\Inventory\Enums;

enum LocationUsage: string
{
    case Internal = 'internal';
    case Supplier = 'supplier';
    case Customer = 'customer';
    case Adjustment = 'adjustment';
    case Transit = 'transit';
    case Production = 'production';
    case Scrap = 'scrap';

    /** Locations whose balances are kept in stock_levels. */
    public function isProjected(): bool
    {
        return $this === self::Internal || $this === self::Transit;
    }

    public function isVirtual(): bool
    {
        return $this !== self::Internal;
    }
}
