<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Models\StockCount;
use Illuminate\Support\Facades\DB;

/**
 * Starts counting: refreshes each line's expected quantity (shown for
 * information only) and, with freeze_location, blocks movements in the
 * subtree until CompleteStockCount.
 */
final class StartStockCount
{
    /** On MySQL a status change can deadlock with a posting that checks for frozen counts. */
    private const ATTEMPTS = 3;

    public function __invoke(StockCount $count): StockCount
    {
        StockCounts::assertEnabled();

        return DB::transaction(function () use ($count): StockCount {
            $locked = StockCounts::lock($count, StockCountStatus::Draft);

            foreach ($locked->lines()->with('stockUnit')->get() as $line) {
                $line->update(['expected_quantity' => (string) StockCounts::expected($line)]);
            }

            $locked->status = StockCountStatus::Counting;
            $locked->started_at = now();
            $locked->save();

            return $count->setRawAttributes($locked->getAttributes(), true);
        }, self::ATTEMPTS);
    }
}
