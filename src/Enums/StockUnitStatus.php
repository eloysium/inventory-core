<?php

namespace Eloysium\Inventory\Enums;

enum StockUnitStatus: string
{
    case Registered = 'registered';
    case InStock = 'in_stock';
    case Reserved = 'reserved';
    case InTransit = 'in_transit';
    case Issued = 'issued';
    case Scrapped = 'scrapped';
    case WrittenOff = 'written_off';

    /** The status of a unit that just arrived at a location with this usage. */
    public static function at(LocationUsage $usage): self
    {
        return match ($usage) {
            LocationUsage::Internal => self::InStock,
            LocationUsage::Transit => self::InTransit,
            LocationUsage::Customer, LocationUsage::Production => self::Issued,
            LocationUsage::Scrap => self::Scrapped,
            LocationUsage::Adjustment => self::WrittenOff,
            LocationUsage::Supplier => self::Registered,
        };
    }
}
