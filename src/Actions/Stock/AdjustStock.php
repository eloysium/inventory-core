<?php

namespace Eloysium\Inventory\Actions\Stock;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Actions\Documents\CreateAdjustment;
use Eloysium\Inventory\Actions\Documents\PostAdjustment;
use Eloysium\Inventory\Data\AdjustmentData;
use Eloysium\Inventory\Data\AdjustmentLineData;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Guards\StockCountFreezeGuard;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockAdjustment;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Lots;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Resolve;
use Eloysium\Inventory\Support\StockUnits;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * One-line quick correction: creates and posts an adjustment document.
 *
 * Retrying with the same idempotency key returns the adjustment the first
 * call created, instead of a second document.
 */
final class AdjustStock
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly CreateAdjustment $create,
        private readonly PostAdjustment $post,
        private readonly StockLedger $ledger,
    ) {}

    public function __invoke(
        Variant|int $variant,
        Location|int $location,
        string|int $quantityDelta,
        ?string $reason = null,
        ?string $unitCost = null,
        PostingOptions $options = new PostingOptions,
        Lot|int|string|null $lot = null,
        StockUnit|int|string|null $unit = null,
    ): StockAdjustment {
        $data = new AdjustmentData($location, [new AdjustmentLineData($variant, $quantityDelta, $unitCost, $lot, $unit)], $reason);
        $key = $options->idempotencyKey;

        if ($key !== null && ($existing = $this->replayed($key, $data, $options, locking: false))) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($data, $options): StockAdjustment {
                // Creating the document locks the variant, and posting checks for frozen counts: lock those first.
                StockCountFreezeGuard::lockFreezes([Resolve::location($data->location)]);

                return ($this->post)(($this->create)($data), $options);
            }, self::ATTEMPTS);
        } catch (IdempotencyKeyConflict|UniqueConstraintViolationException $e) {
            // A concurrent request with the same key committed first; our document was rolled back.
            if ($key !== null && ($existing = $this->replayed($key, $data, $options, locking: true))) {
                return $existing;
            }

            throw $e;
        }
    }

    /** The adjustment an earlier call with this key created, or null if the key is unused. */
    private function replayed(string $key, AdjustmentData $data, PostingOptions $options, bool $locking): ?StockAdjustment
    {
        $batch = $this->ledger->findByKey($key, $locking);

        if ($batch === null) {
            return null;
        }

        $model = Inventory::model('stock_adjustment', StockAdjustment::class);
        // Locking reads throughout: inside a caller's transaction under REPEATABLE READ,
        // plain reads would use a snapshot older than the batch just found.
        $adjustment = $batch->source_type === (new $model)->getMorphClass()
            ? $model::query()->whereKey($batch->source_id)->sharedLock()->first()
            : null;

        if (! $adjustment instanceof StockAdjustment || ! $this->matches($adjustment, $data) || ! $this->post->replays($adjustment, $options)) {
            throw IdempotencyKeyConflict::forKey($key);
        }

        return $adjustment;
    }

    private function matches(StockAdjustment $adjustment, AdjustmentData $data): bool
    {
        $lines = $adjustment->lines()->sharedLock()->get();
        $wanted = $data->lines[0];
        $line = $lines->first();

        if ($lines->count() !== 1 || $line === null) {
            return false;
        }

        $sameCost = $line->unit_cost === null || $wanted->unitCost === null
            ? $line->unit_cost === null && $wanted->unitCost === null
            : BigDecimal::of($line->unit_cost)->isEqualTo(Quantity::of($wanted->unitCost)->toBigDecimal());

        return $adjustment->location_id === Resolve::location($data->location)->id
            && $adjustment->reason === $data->reason
            && $line->variant_id === Resolve::variant($wanted->variant)->id
            && $line->lot_id === Lots::replayed($line->variant, $wanted->lot, $line->lot)?->id
            && StockUnits::same($wanted->unit, $line->stockUnit)
            && Quantity::of($line->quantity_delta)->isEqualTo(Quantity::of($wanted->quantityDelta))
            && $sameCost;
    }
}
