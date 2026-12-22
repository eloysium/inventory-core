<?php

namespace Eloysium\Inventory\Enums;

/** draft -> counting -> review -> posted -> reversed; any open state -> cancelled. */
enum StockCountStatus: string
{
    case Draft = 'draft';
    case Counting = 'counting';
    case Review = 'review';
    case Posted = 'posted';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';
}
