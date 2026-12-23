<?php

namespace Eloysium\Inventory\Exceptions;

class LotExpired extends InventoryException
{
    public function errorCode(): string
    {
        return 'lot_expired';
    }

    public static function on(string $code, string $sku, string $expiresAt): self
    {
        return self::make("Lot [{$code}] of [{$sku}] expired on {$expiresAt} and cannot be issued.", ['lot' => $code, 'sku' => $sku, 'expires_at' => $expiresAt]);
    }
}
