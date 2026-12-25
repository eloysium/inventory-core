<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Models\StockCount;
use Illuminate\Support\Facades\DB;

/** Ends counting (and any freeze); the count moves to review before posting. */
final class CompleteStockCount
{
    /** On MySQL a status change can deadlock with a posting that checks for frozen counts. */
    private const ATTEMPTS = 3;

    public function __invoke(StockCount $count): StockCount
    {
        StockCounts::assertEnabled();

        return DB::transaction(function () use ($count): StockCount {
            StockCounts::lockFreeze($count);
            $locked = StockCounts::lock($count, StockCountStatus::Counting);
            $locked->status = StockCountStatus::Review;
            $locked->save();

            return $count->setRawAttributes($locked->getAttributes(), true);
        }, self::ATTEMPTS);
    }
}
