<?php

namespace Eloysium\Inventory\Enums;

/**
 * draft -> in_transit -> received -> reversed; in_transit -> discrepancy -> received;
 * draft or in_transit -> cancelled. With transfers.two_step off, draft -> received.
 */
enum TransferStatus: string
{
    case Draft = 'draft';
    case InTransit = 'in_transit';
    case Discrepancy = 'discrepancy';
    case Received = 'received';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';
}
