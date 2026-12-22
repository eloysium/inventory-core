<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Models\Variant;

final class ArchiveVariant
{
    public function __invoke(Variant $variant): void
    {
        if ($variant->isDefault()) {
            throw InvalidProduct::cannotArchiveDefaultVariant($variant->sku);
        }

        $variant->is_active = false;
        $variant->save();
        $variant->delete();
    }
}
