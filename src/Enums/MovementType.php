<?php

namespace Eloysium\Inventory\Enums;

enum MovementType: string
{
    case Opening = 'opening';
    case Receipt = 'receipt';
    case Issue = 'issue';
    case Transfer = 'transfer';
    case Adjustment = 'adjustment';
    case Count = 'count';
    case Scrap = 'scrap';
    case Reversal = 'reversal';
}
