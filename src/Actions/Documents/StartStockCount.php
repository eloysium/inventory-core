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
    public function __invoke(StockCount $count): StockCount
    {
        StockCounts::assertEnabled();

        return DB::transaction(function () use ($count): StockCount {
            $locked = StockCounts::lock($count, StockCountStatus::Draft);

            foreach ($locked->lines as $line) {
                $line->update(['expected_quantity' => (string) StockCounts::onHand($line->variant_id, $line->location_id)]);
            }

            $locked->status = StockCountStatus::Counting;
            $locked->started_at = now();
            $locked->save();

            return $count->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
