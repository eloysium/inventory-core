<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Enums\DocumentStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockAdjustment;
use Illuminate\Support\Facades\DB;

final class CancelAdjustment
{
    public function __invoke(StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment): StockAdjustment {
            // Same row lock as PostAdjustment, so a draft is either posted or cancelled, never both.
            $model = Inventory::model('stock_adjustment', StockAdjustment::class);
            $locked = $model::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== DocumentStatus::Draft) {
                throw DocumentStateInvalid::expected($locked->number, 'draft', $locked->status->value);
            }

            $locked->status = DocumentStatus::Cancelled;
            $locked->save();

            return $adjustment->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
