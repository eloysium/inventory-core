<?php

namespace Eloysium\Inventory\Enums;

enum Ability: string
{
    case ProductsView = 'inventory.products.view';
    case ProductsManage = 'inventory.products.manage';
    case LocationsManage = 'inventory.locations.manage';
    case StockView = 'inventory.stock.view';
    case StockReceive = 'inventory.stock.receive';
    case StockIssue = 'inventory.stock.issue';
    case StockTransfer = 'inventory.stock.transfer';
    case StockAdjust = 'inventory.stock.adjust';
    case StockReverse = 'inventory.stock.reverse';
    case CountsManage = 'inventory.counts.manage';
    case ReservationsManage = 'inventory.reservations.manage';
    case ReportsView = 'inventory.reports.view';
    case SettingsManage = 'inventory.settings.manage';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $a) => $a->value, self::cases());
    }
}
