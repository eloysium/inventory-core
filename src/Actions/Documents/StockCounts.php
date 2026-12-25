<?php

namespace Eloysium\Inventory\Actions\Documents;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockCountLine;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Support\Decimals;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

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

    /**
     * Call before lock() when a count that may be freezing stops counting. On
     * MySQL the freeze check of a posting locks the status index, then the
     * row. Changing the status of a locked row takes them the other way
     * around, and with enough postings that deadlocks on every attempt.
     * So take the index entry first here too.
     *
     * A cancelled count still deadlocks with postings waiting for it: its new
     * entry goes in the gap before the old one, where they already queue. The
     * posting is then rolled back, and retries.
     */
    public static function lockFreeze(StockCount $count): void
    {
        // Only for a count that has the entry: looking for a missing one locks the gap where counts start.
        // A model loaded without these columns skips this and relies on the retries.
        $known = $count->getAttributes();
        $freezing = ($known['freeze_location'] ?? false) && ($known['status'] ?? null) === StockCountStatus::Counting->value;

        if (! $freezing || ! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        Inventory::model('stock_count', StockCount::class)::query()
            ->forceIndex(Inventory::index('stock_counts', 'status_freeze_location_index'))
            ->where('status', StockCountStatus::Counting)->where('freeze_location', true)->whereKey($count->id)
            ->lockForUpdate()->first(['id']);
    }

    /**
     * The count's lines (or one unit's), in line order, with the count locked.
     * Nobody else can change them then, and in our own transaction a plain
     * read is current. In a caller's it may use an older snapshot, so it has
     * to lock, through the index that starts with count_id: MySQL would
     * otherwise scan, and lock, the lines of every count.
     *
     * @return Collection<int, StockCountLine>
     */
    public static function lines(StockCount $count, ?int $unitId = null): Collection
    {
        $query = $count->lines()
            ->when($unitId !== null, fn ($q) => $q->where('stock_unit_id', $unitId));

        if (DB::transactionLevel() > 1) {
            $query->sharedLock();

            // Postgres locks only the rows it returns, and Laravel has no index hint for it.
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $query->forceIndex(Inventory::index('stock_count_lines', 'item_unique'));
            }
        }

        return $query->get()->sortBy('id')->values();
    }

    public static function covers(StockCount $count, Location $location): bool
    {
        return $location->id === $count->location_id || $location->isDescendantOf($count->location);
    }

    /** On hand now of a line without a unit. Pass locking, with the variant locked, for a figure to post against. */
    public static function onHand(StockCountLine $line, bool $locking = false): BigDecimal
    {
        // The whole unique key, so the lock is on this row alone.
        $level = Inventory::model('stock_level', StockLevel::class)::query()
            ->where('variant_id', $line->variant_id)->where('location_id', $line->location_id)->where('lot_key', $line->lot_id ?? 0)
            ->when($locking, fn ($q) => $q->sharedLock())
            ->first(['id', 'on_hand']);

        return Decimals::fromDatabase($level?->on_hand);
    }

    /** What the system has now for a line, for information: its unit may be there or not. */
    public static function expected(StockCountLine $line): BigDecimal
    {
        return $line->stock_unit_id === null
            ? self::onHand($line)
            : self::unitQuantity($line->stockUnit?->location_id === $line->location_id);
    }

    public static function unitQuantity(bool $present): BigDecimal
    {
        return BigDecimal::of($present ? 1 : 0);
    }
}
