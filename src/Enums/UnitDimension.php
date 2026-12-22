<?php

namespace Eloysium\Inventory\Enums;

enum UnitDimension: string
{
    case Count = 'count';
    case Mass = 'mass';
    case Volume = 'volume';
    case Length = 'length';
    case Area = 'area';
    case Time = 'time';
}
