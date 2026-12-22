<?php

namespace Eloysium\Inventory\Enums;

enum LocationType: string
{
    case Warehouse = 'warehouse';
    case Zone = 'zone';
    case Bin = 'bin';
    case Virtual = 'virtual';
}
