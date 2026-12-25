<?php

namespace Eloysium\Inventory\Actions\Documents;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Contracts\CurrentUserResolver;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\DocumentStatus;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Events\AdjustmentPosted;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockAdjustment;
use Eloysium\Inventory\Support\Quantity;
use Illuminate\Support\Facades\DB;

/**
 * Posts a draft adjustment: additions come from the virtual Inventory
 * Adjustment location, removals go to it.
 */
final class PostAdjustment
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly StockLedger $ledger,
        private readonly CurrentUserResolver $user,
    ) {}

    public function __invoke(StockAdjustment $adjustment, PostingOptions $options = new PostingOptions): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment, $options): StockAdjustment {
            $model = Inventory::model('stock_adjustment', StockAdjustment::class);
            $locked = $model::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();

            // A retry of a posting that already succeeded returns the document as is.
            if ($locked->status === DocumentStatus::Posted && $this->replays($locked, $options)) {
                return $adjustment->setRawAttributes($locked->getAttributes(), true);
            }

            if ($locked->status !== DocumentStatus::Draft) {
                throw DocumentStateInvalid::expected($locked->number, 'draft', $locked->status->value);
            }

            $posted = $this->ledger->post($this->batchFor($locked, $options));

            $userId = $this->user->id();
            $locked->status = DocumentStatus::Posted;
            $locked->batch_id = $posted->batch->id;
            $locked->posted_at = now();
            $locked->posted_by = $userId === null ? null : (string) $userId;
            $locked->save();

            event(new AdjustmentPosted($locked));

            return $adjustment->setRawAttributes($locked->getAttributes(), true);
        }, self::ATTEMPTS);
    }

    /**
     * Whether posting this (already posted) adjustment with these options is a
     * retry of the request that posted it. Throws when the idempotency key
     * matches but the request differs.
     */
    public function replays(StockAdjustment $adjustment, PostingOptions $options): bool
    {
        // AdjustStock calls this outside our transaction. With one here, batchFor() can tell whether a caller has another.
        return DB::transaction(fn () => Replay::matches($adjustment->batch_id, $options, fn () => $this->batchFor($adjustment, $options)));
    }

    private function batchFor(StockAdjustment $adjustment, PostingOptions $options): MovementBatch
    {
        $virtual = Location::system(LocationUsage::Adjustment);
        $location = $adjustment->location;
        $lines = [];

        // A caller's transaction may have an older snapshot, so lock there. Not in our own: on MySQL
        // it would also lock the gap where new adjustments insert their lines.
        $rows = $adjustment->lines()->with(['variant.product.baseUnit', 'lot', 'stockUnit'])
            ->when(DB::transactionLevel() > 1, fn ($q) => $q->sharedLock())->get()->sortBy('id');

        foreach ($rows as $line) {
            $delta = Quantity::of($line->quantity_delta);
            $adding = $delta->isPositive();

            $lines[] = new PlannedMovement(
                variant: $line->variant,
                from: $adding ? $virtual : $location,
                to: $adding ? $location : $virtual,
                quantity: $adding ? $delta : $delta->negated(),
                unitCost: $adding && $line->unit_cost !== null ? BigDecimal::of($line->unit_cost) : null,
                source: $line,
                lot: $line->lot,
                unit: $line->stockUnit,
            );
        }

        return new MovementBatch(MovementType::Adjustment, $lines, new PostingOptions(
            idempotencyKey: $options->idempotencyKey,
            occurredAt: $options->occurredAt,
            reason: $options->reason ?? $adjustment->reason,
            notes: $options->notes ?? $adjustment->notes,
            meta: $options->meta,
            source: $adjustment,
        ));
    }
}
