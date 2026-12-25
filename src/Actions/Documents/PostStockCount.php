<?php

namespace Eloysium\Inventory\Actions\Documents;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Eloysium\Inventory\Contracts\CurrentUserResolver;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Events\StockCountPosted;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Guards\StockCountFreezeGuard;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockCountLine;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Posts a reviewed count. Each counted line's difference is
 * counted − (on hand when it was counted, stored by RecordCount), and only
 * differences move stock, as `count` movements to or from Inventory
 * Adjustment. The difference and its cost are stored on the line (spec
 * §8.6), so the variance never changes afterwards.
 *
 * A serial found away from its recorded location is moved there when that
 * location is in the counted subtree, at no difference in value; elsewhere
 * in stock, the posting is refused until it is transferred. A unit that
 * moved since it was counted is left where it is (spec §4.3).
 *
 * Uncounted lines are left alone, unless $zeroUncounted: then they count as
 * zero at posting time, except those of a unit found elsewhere in the count.
 */
final class PostStockCount
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly StockLedger $ledger,
        private readonly CurrentUserResolver $user,
    ) {}

    public function __invoke(StockCount $count, bool $zeroUncounted = false, PostingOptions $options = new PostingOptions): StockCount
    {
        StockCounts::assertEnabled();

        return DB::transaction(function () use ($count, $zeroUncounted, $options): StockCount {
            $locked = StockCounts::lock($count, StockCountStatus::Review, StockCountStatus::Posted, StockCountStatus::Reversed);

            if ($locked->status !== StockCountStatus::Review) {
                if (Replay::matches($locked->batch_id, $options, fn () => $this->postedBatch($locked, $options), $locked->last_idempotency_key)) {
                    return $count->setRawAttributes($locked->getAttributes(), true);
                }

                StockCounts::lock($locked, StockCountStatus::Review); // throws: already posted
            }

            // Before any variant lock: on MySQL a posting that checks for frozen counts can hold the
            // gap this status goes into while it waits for our variants.
            $locked->status = StockCountStatus::Posted;
            $locked->save();

            $plan = $this->plan($locked, $zeroUncounted);
            $batch = $this->batch($locked, $this->movements($plan), $options);
            $costs = [];

            if ($batch->lines !== []) {
                $posted = $this->ledger->post($batch);
                $locked->batch_id = $posted->batch->id;

                foreach ($posted->movements as $i => $movement) {
                    // A misplaced unit only changes place: no gain at one end, no loss at the other.
                    if (! $batch->lines[$i]->isInternal()) {
                        $costs[(int) $movement->source_id] = BigDecimal::of($movement->total_cost);
                    }
                }
            }

            foreach ($plan as $entry) {
                $cost = $costs[$entry->line->id] ?? BigDecimal::zero();

                $entry->line->update([
                    'counted_quantity' => (string) $entry->counted,
                    'counted_at' => $entry->countedAt,
                    'unit_movement_id' => $entry->unitMovementId,
                    'unit_location_id' => $entry->unitLocationId,
                    'system_quantity' => (string) $entry->system,
                    'difference_quantity' => (string) $entry->difference,
                    'difference_cost' => (string) ($entry->difference->isNegative() ? $cost->negated() : $cost),
                ]);
            }

            $userId = $this->user->id();
            $locked->last_idempotency_key = $options->idempotencyKey;
            $locked->posted_at = now();
            $locked->posted_by = $userId === null ? null : (string) $userId;
            $locked->save();

            event(new StockCountPosted($locked));

            return $count->setRawAttributes($locked->getAttributes(), true);
        }, self::ATTEMPTS);
    }

    /** @return list<CountedLine> In line order. */
    private function plan(StockCount $count, bool $zeroUncounted): array
    {
        $lines = $this->lines($count);
        $found = [];

        foreach ($lines as $line) {
            if ($line->stock_unit_id !== null && $this->isFound($line)) {
                $found[$line->stock_unit_id] = true;
            }
        }

        $lines = $lines->filter(fn (StockCountLine $line) => $line->counted_quantity !== null || ($zeroUncounted && ! isset($found[$line->stock_unit_id ?? 0])));
        $units = $this->lockStock($lines);
        $virtual = Location::system(LocationUsage::Adjustment);
        $now = CarbonImmutable::now();
        $plan = [];
        $outside = [];

        foreach ($lines as $line) {
            $countedAt = $line->counted_at === null ? $now : CarbonImmutable::instance($line->counted_at);
            $counted = Quantity::of($line->counted_quantity ?? 0);

            if ($this->matches($line)) {
                $plan[] = new CountedLine($line, $counted, $countedAt, $counted, null, null, $line->unit_movement_id, $line->unit_location_id);

                continue;
            }

            if ($line->stock_unit_id === null) {
                $system = Quantity::of($line->system_quantity ?? StockCounts::onHand($line, locking: true));
                [$from, $to] = match (true) {
                    $counted->isEqualTo($system) => [null, null],
                    $counted->minus($system)->isPositive() => [$virtual, $line->location],
                    default => [$line->location, $virtual],
                };
                $plan[] = new CountedLine($line, $counted, $countedAt, $system, $from, $to);

                continue;
            }

            $unit = $units[$line->stock_unit_id];
            $uncounted = $line->counted_quantity === null;
            $system = Quantity::of($line->system_quantity ?? StockCounts::unitQuantity($unit->location_id === $line->location_id));
            $stayed = $uncounted || $unit->last_movement_id === $line->unit_movement_id;
            $from = $to = null;

            if ($stayed && $this->isFound($line) && $system->isZero()) {
                $recorded = $line->unitLocation;
                $inStock = $recorded !== null && $recorded->usage->isProjected();

                if ($inStock && ! ($recorded->usage === LocationUsage::Internal && StockCounts::covers($count, $recorded))) {
                    $outside[] = ['sku' => $line->variant->sku, 'serial' => $unit->serial_number, 'location' => $recorded->full_code];
                }

                [$from, $to] = [$inStock ? $recorded : $virtual, $line->location];
            } elseif ($stayed && $counted->isZero() && ! $system->isZero() && ! isset($found[$line->stock_unit_id])) {
                [$from, $to] = [$line->location, $virtual];
            }

            $plan[] = new CountedLine(
                $line, $counted, $countedAt, $system, $from, $to,
                $uncounted ? $unit->last_movement_id : $line->unit_movement_id,
                $uncounted ? $unit->location_id : $line->unit_location_id,
            );
        }

        if ($outside !== []) {
            throw InvalidStockUnit::outsideCount($count->number, $outside);
        }

        return $plan;
    }

    private function isFound(StockCountLine $line): bool
    {
        return $line->counted_quantity !== null && Quantity::of($line->counted_quantity)->isPositive();
    }

    /** Counted, and equal to what the system had: it moves nothing. */
    private function matches(StockCountLine $line): bool
    {
        return $line->counted_quantity !== null && $line->counted_quantity === $line->system_quantity;
    }

    /**
     * Locks the variants this posting may move, after any counts freezing the
     * places involved (spec §5.1), and reads the units. Only then is it final
     * whether a unit moved since, and what an uncounted line still has.
     *
     * @param  Collection<int, StockCountLine>  $lines
     * @return array<int, StockUnit> By id, without those of lines that match.
     */
    private function lockStock(Collection $lines): array
    {
        // Leave the variants of matching lines to others.
        $lines = $lines->reject(fn (StockCountLine $line) => $this->matches($line));

        if ($lines->isEmpty()) {
            return [];
        }

        StockCountFreezeGuard::lockFreezes([
            ...$lines->map(fn (StockCountLine $line) => $line->location)->unique('id')->values()->all(),
            ...$lines->map(fn (StockCountLine $line) => $line->unitLocation)->filter()->unique('id')->values()->all(),
        ]);
        VariantLocks::acquire($lines->pluck('variant_id')->all());

        $unitIds = $lines->pluck('stock_unit_id')->filter()->unique()->values()->all();

        // Locking read: our snapshot may predate a posting we just waited for.
        return $unitIds === [] ? [] : Inventory::model('stock_unit', StockUnit::class)::query()
            ->whereKey($unitIds)->orderBy('id')->sharedLock()->get()->keyBy('id')->all();
    }

    /**
     * @param  list<CountedLine>  $plan
     * @return list<PlannedMovement>
     */
    private function movements(array $plan): array
    {
        $movements = [];

        foreach ($plan as $entry) {
            if ($entry->from === null || $entry->to === null) {
                continue;
            }

            $movements[] = $this->movement($entry->line, $entry->from, $entry->to, $entry->difference->isPositive() ? $entry->difference : $entry->difference->negated());
        }

        return $movements;
    }

    /** The batch this request would have posted, from the movements the first attempt made. */
    private function postedBatch(StockCount $count, PostingOptions $options): MovementBatch
    {
        $lines = $this->lines($count)->keyBy('id');

        // Locking read: our snapshot may be older than the batch. Sorted here: with ORDER BY id MySQL may scan, and lock, the whole table.
        $posted = Inventory::model('stock_movement', StockMovement::class)::query()
            ->with(['fromLocation', 'toLocation'])->where('batch_id', $count->batch_id)->sharedLock()->get()->sortBy('id');

        $movements = [];

        foreach ($posted as $movement) {
            $movements[] = $this->movement($lines[(int) $movement->source_id], $movement->fromLocation, $movement->toLocation, Quantity::of($movement->quantity));
        }

        return $this->batch($count, $movements, $options);
    }

    private function movement(StockCountLine $line, Location $from, Location $to, Quantity $quantity): PlannedMovement
    {
        return new PlannedMovement(
            variant: $line->variant,
            from: $from,
            to: $to,
            quantity: $quantity,
            source: $line,
            reason: $line->reason,
            lot: $line->lot,
            unit: $line->stockUnit,
        );
    }

    /** @param  list<PlannedMovement>  $movements */
    private function batch(StockCount $count, array $movements, PostingOptions $options): MovementBatch
    {
        return new MovementBatch(MovementType::Count, $movements, new PostingOptions(
            idempotencyKey: $options->idempotencyKey,
            occurredAt: $options->occurredAt,
            reason: $options->reason ?? $count->reason,
            notes: $options->notes ?? $count->notes,
            meta: $options->meta,
            source: $count,
        ));
    }

    /** @return Collection<int, StockCountLine> */
    private function lines(StockCount $count): Collection
    {
        return StockCounts::lines($count)->load(['variant.product.baseUnit', 'location', 'lot', 'stockUnit', 'unitLocation']);
    }
}
