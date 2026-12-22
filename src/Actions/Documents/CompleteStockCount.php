<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Models\StockCount;
use Illuminate\Support\Facades\DB;

/** Ends counting (and any freeze); the count moves to review before posting. */
final class CompleteStockCount
{
    public function __invoke(StockCount $count): StockCount
    {
        StockCounts::assertEnabled();

        return DB::transaction(function () use ($count): StockCount {
            $locked = StockCounts::lock($count, StockCountStatus::Counting);
            $locked->status = StockCountStatus::Review;
            $locked->save();

            return $count->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
