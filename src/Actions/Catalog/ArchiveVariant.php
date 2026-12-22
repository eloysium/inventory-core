<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\StockPresence;
use Illuminate\Support\Facades\DB;

final class ArchiveVariant
{
    public function __invoke(Variant $variant): void
    {
        if ($variant->isDefault()) {
            throw InvalidProduct::cannotArchiveDefaultVariant($variant->sku);
        }

        DB::transaction(function () use ($variant): void {
            StockPresence::assertNone([$variant->id]);
            $variant->is_active = false;
            $variant->save();
            $variant->delete();
        });
    }
}
