<?php

namespace Eloysium\Inventory\Actions\Documents;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Support\Decimals;

/**
 * Shared steps of the stock count Actions.
 *
 * @internal
 */
final class StockCounts
{
    public static function assertEnabled(): void
    {
        if (! Inventory::feature('stock_counts')) {
            throw DocumentStateInvalid::featureDisabled('stock_counts');
        }
    }

    /** Lock the count row and check its status. */
    public static function lock(StockCount $count, StockCountStatus ...$allowed): StockCount
    {
        $model = Inventory::model('stock_count', StockCount::class);
        $locked = $model::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();

        if (! in_array($locked->status, $allowed, true)) {
            $expected = implode(' or ', array_map(fn (StockCountStatus $s) => $s->value, $allowed));

            throw DocumentStateInvalid::expected($locked->number, $expected, $locked->status->value);
        }

        return $locked;
    }

    public static function onHand(int $variantId, int $locationId): BigDecimal
    {
        $level = Inventory::model('stock_level', StockLevel::class)::query()
            ->where('variant_id', $variantId)->where('location_id', $locationId)->where('lot_key', 0)
            ->value('on_hand');

        return Decimals::fromDatabase($level);
    }

    /** The newest movement id now: marks "stock as it stands at this moment". */
    public static function movementMark(): int
    {
        return (int) Inventory::model('stock_movement', StockMovement::class)::query()->max('id');
    }

    /**
     * On hand at a location as it stood when the line was counted: movements
     * up to the line's mark (spec §4.3). Movements posted while the count is
     * open, before or after the item was counted, then don't distort the
     * difference. Ids, not timestamps: created_at has one-second resolution.
     */
    public static function onHandAt(int $variantId, int $locationId, int $mark): BigDecimal
    {
        $row = Inventory::model('stock_movement', StockMovement::class)::query()
            ->where('variant_id', $variantId)
            ->where('id', '<=', $mark)
            ->where(fn ($q) => $q->where('to_location_id', $locationId)->orWhere('from_location_id', $locationId))
            ->selectRaw('sum(case when to_location_id = ? then quantity else 0 end) as qty_in', [$locationId])
            ->selectRaw('sum(case when from_location_id = ? then quantity else 0 end) as qty_out', [$locationId])
            ->toBase()->first();

        return Decimals::fromDatabase($row?->qty_in)->minus(Decimals::fromDatabase($row?->qty_out));
    }
}
