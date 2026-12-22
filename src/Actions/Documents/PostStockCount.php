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
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockCountLine;
use Eloysium\Inventory\Support\Quantity;
use Illuminate\Support\Facades\DB;

/**
 * Posts a reviewed count. Each counted line's difference is
 * counted − (on hand as of counted_at), and only differences move stock, as
 * `count` movements to or from Inventory Adjustment. System quantity,
 * difference and its cost are stored on the line (spec §8.6), so the
 * variance never changes afterwards.
 *
 * Uncounted lines are left alone, unless $zeroUncounted: then they count as
 * zero at posting time.
 */
final class PostStockCount
{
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
                if (Replay::matches($locked->batch_id, $options, fn () => $this->batch($locked, $this->storedPlan($locked), $options), $locked->last_idempotency_key)) {
                    return $count->setRawAttributes($locked->getAttributes(), true);
                }

                StockCounts::lock($locked, StockCountStatus::Review); // throws: already posted
            }

            $plan = $this->plan($locked, $zeroUncounted, CarbonImmutable::now(), StockCounts::movementMark());
            $batch = $this->batch($locked, $plan, $options);
            $costs = [];

            if ($batch->lines !== []) {
                $posted = $this->ledger->post($batch);
                $locked->batch_id = $posted->batch->id;

                foreach ($posted->movements as $movement) {
                    $costs[(int) $movement->source_id] = BigDecimal::of($movement->total_cost);
                }
            }

            foreach ($plan as [$line, $counted, $countedAt, $system, $difference]) {
                $cost = $costs[$line->id] ?? BigDecimal::zero();

                $line->update([
                    'counted_quantity' => (string) $counted,
                    'counted_at' => $countedAt,
                    'as_of_movement_id' => $line->as_of_movement_id,
                    'system_quantity' => (string) $system,
                    'difference_quantity' => (string) $difference,
                    'difference_cost' => (string) ($difference->isNegative() ? $cost->negated() : $cost),
                ]);
            }

            $userId = $this->user->id();
            $locked->status = StockCountStatus::Posted;
            $locked->last_idempotency_key = $options->idempotencyKey;
            $locked->posted_at = now();
            $locked->posted_by = $userId === null ? null : (string) $userId;
            $locked->save();

            event(new StockCountPosted($locked));

            return $count->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * @return list<array{0: StockCountLine, 1: Quantity, 2: CarbonImmutable, 3: Quantity, 4: Quantity}>
     *                                                                                                    line, counted, counted at, system, difference
     */
    private function plan(StockCount $count, bool $zeroUncounted, CarbonImmutable $now, int $mark): array
    {
        $plan = [];

        foreach ($this->lines($count) as $line) {
            if ($line->counted_quantity === null && ! $zeroUncounted) {
                continue;
            }

            $counted = Quantity::of($line->counted_quantity ?? 0);
            $at = $line->counted_at ? CarbonImmutable::instance($line->counted_at) : $now;
            $lineMark = $line->as_of_movement_id ?? $mark;
            $line->as_of_movement_id = $lineMark;
            $system = Quantity::of(StockCounts::onHandAt($line->variant_id, $line->location_id, $lineMark));

            $plan[] = [$line, $counted, $at, $system, $counted->minus($system)];
        }

        return $plan;
    }

    /**
     * The plan the first posting used, from the values it stored.
     *
     * @return list<array{0: StockCountLine, 1: Quantity, 2: CarbonImmutable, 3: Quantity, 4: Quantity}>
     */
    private function storedPlan(StockCount $count): array
    {
        $plan = [];

        foreach ($this->lines($count) as $line) {
            if ($line->difference_quantity === null || $line->counted_at === null) {
                continue;
            }

            $plan[] = [
                $line,
                Quantity::of((string) $line->counted_quantity),
                CarbonImmutable::instance($line->counted_at),
                Quantity::of((string) $line->system_quantity),
                Quantity::of($line->difference_quantity),
            ];
        }

        return $plan;
    }

    /** @param  list<array{0: StockCountLine, 1: Quantity, 2: CarbonImmutable, 3: Quantity, 4: Quantity}>  $plan */
    private function batch(StockCount $count, array $plan, PostingOptions $options): MovementBatch
    {
        $virtual = Location::system(LocationUsage::Adjustment);
        $lines = [];

        foreach ($plan as [$line, , , , $difference]) {
            if ($difference->isZero()) {
                continue;
            }

            $gain = $difference->isPositive();

            $lines[] = new PlannedMovement(
                variant: $line->variant,
                from: $gain ? $virtual : $line->location,
                to: $gain ? $line->location : $virtual,
                quantity: $gain ? $difference : $difference->negated(),
                source: $line,
                reason: $line->reason,
            );
        }

        return new MovementBatch(MovementType::Count, $lines, new PostingOptions(
            idempotencyKey: $options->idempotencyKey,
            occurredAt: $options->occurredAt,
            reason: $options->reason ?? $count->reason,
            notes: $options->notes ?? $count->notes,
            meta: $options->meta,
            source: $count,
        ));
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, StockCountLine> */
    private function lines(StockCount $count)
    {
        // Locking read: the count row is locked, but a plain read could use an older snapshot.
        return $count->lines()->with(['variant.product.baseUnit', 'location'])->orderBy('id')->sharedLock()->get();
    }
}
