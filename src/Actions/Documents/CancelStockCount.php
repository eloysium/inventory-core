<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Models\StockCount;
use Illuminate\Support\Facades\DB;

/** Abandons a count that has not been posted. Nothing moves. */
final class CancelStockCount
{
    /** On MySQL a status change can deadlock with a posting that checks for frozen counts. */
    private const ATTEMPTS = 3;

    public function __invoke(StockCount $count): StockCount
    {
        return DB::transaction(function () use ($count): StockCount {
            StockCounts::lockFreeze($count);
            $locked = StockCounts::lock($count, StockCountStatus::Draft, StockCountStatus::Counting, StockCountStatus::Review);
            $locked->status = StockCountStatus::Cancelled;
            $locked->save();

            return $count->setRawAttributes($locked->getAttributes(), true);
        }, self::ATTEMPTS);
    }
}
