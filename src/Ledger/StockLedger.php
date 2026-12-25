<?php

namespace Eloysium\Inventory\Ledger;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Eloysium\Inventory\Contracts\CostingMethod;
use Eloysium\Inventory\Contracts\CurrentUserResolver;
use Eloysium\Inventory\Contracts\MovementGuard;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Events\StockMoved;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Exceptions\InvalidConfiguration;
use Eloysium\Inventory\Exceptions\InsufficientAvailableStock;
use Eloysium\Inventory\Exceptions\InsufficientStock;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Exceptions\LotExpired;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Lots;
use Eloysium\Inventory\Support\Rounding;
use Eloysium\Inventory\Support\StockUnits;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of stock_movements and stock_levels, and of where serial
 * units are (spec §5).
 */
final class StockLedger
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly CostingMethod $costing,
        private readonly CurrentUserResolver $user,
        private readonly Container $container,
    ) {}

    public function post(MovementBatch $batch): PostedBatch
    {
        if ($batch->lines === []) {
            throw InvalidMovement::emptyBatch();
        }

        $hash = $batch->payloadHash();
        $key = $batch->options->idempotencyKey;

        if ($key !== null && ($existing = $this->findByKey($key))) {
            return $this->replay($existing, $key, $hash);
        }

        try {
            // Retries deadlocks and serialization failures when this is the outermost
            // transaction; inside a caller's transaction Laravel rethrows them.
            return DB::transaction(fn () => $this->write($batch, $hash), self::ATTEMPTS);
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent request with the same key committed first.
            if ($key !== null && ($existing = $this->findByKey($key, locking: true))) {
                return $this->replay($existing, $key, $hash);
            }

            throw $e;
        }
    }

    private function write(MovementBatch $batch, string $hash): PostedBatch
    {
        $occurredAt = $this->occurredAt($batch);

        foreach ($batch->lines as $line) {
            $this->validate($line);
        }

        // Resolved per posting, so guards tagged after boot still apply.
        foreach ($this->container->tagged(MovementGuard::TAG) as $guard) {
            if (! $guard instanceof MovementGuard) {
                throw InvalidConfiguration::invalidGuard($guard::class);
            }

            $guard->check($batch);
        }

        $userId = $this->user->id();
        $userId = $userId === null ? null : (string) $userId;
        $options = $batch->options;

        // Insert the batch first (spec §5.1 step 1): a concurrent request with
        // the same idempotency key blocks on the unique index here, then fails
        // with a unique violation and replays, instead of racing on the stock.
        // Inserts of different keys never block each other.
        $batchModel = Inventory::model('stock_movement_batch', StockMovementBatch::class);
        $posted = $batchModel::query()->create([
            'idempotency_key' => $options->idempotencyKey,
            'payload_hash' => $hash,
            'type' => $batch->type,
            'source_type' => $options->source?->getMorphClass(),
            'source_id' => $options->source?->getKey(),
            'reverses_batch_id' => $batch->reversesBatchId,
            'reason' => $options->reason,
            'created_by' => $userId,
        ]);

        $context = $this->lock($batch);
        $this->assertNotExpired($batch, $occurredAt);
        $units = UnitTracker::lock($batch);

        foreach ($batch->lines as $line) {
            $line = $units->prepare($line);
            $totals[] = $total = $this->costing->cost($line, $context);
            $context->apply($line);
            $units->move($line, $total);
        }

        $this->assertBalances($context);

        $movementModel = Inventory::model('stock_movement', StockMovement::class);
        $movements = collect();

        foreach ($batch->lines as $i => $line) {
            $total = $totals[$i];
            $source = $line->source ?? $options->source;

            $movements->push($movement = $movementModel::query()->create([
                'batch_id' => $posted->id,
                'type' => $batch->type,
                'variant_id' => $line->variant->id,
                'from_location_id' => $line->from->id,
                'to_location_id' => $line->to->id,
                'lot_id' => $line->lot?->id,
                'stock_unit_id' => $line->unit?->id,
                'quantity' => (string) $line->quantity,
                'total_cost' => (string) $total,
                'unit_cost' => (string) $total->dividedBy($line->quantity->toBigDecimal(), 6, Rounding::halfUp()),
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'reverses_id' => $line->reversesId,
                'reason' => $line->reason ?? $options->reason,
                'notes' => $options->notes,
                'meta' => $options->meta,
                'occurred_at' => $occurredAt,
                'created_by' => $userId,
            ]));
            $units->moved($line, $movement->id);
        }

        foreach ($context->levels() as $level) {
            $level->save();
        }

        foreach ($context->variants as $variant) {
            $variant->save();
        }

        $units->save();

        $result = new PostedBatch($posted, $movements);

        // StockMoved implements ShouldDispatchAfterCommit: listeners run only if the posting commits.
        event(new StockMoved($result));

        return $result;
    }

    private function validate(PlannedMovement $line): void
    {
        $variant = $line->variant;
        $product = $variant->product;

        if ($variant->trashed() || ! $variant->is_active || $product->trashed() || ! $product->is_active || ! $product->type->touchesLedger()) {
            throw InvalidMovement::nonStockable($variant->sku);
        }

        // Batch products need a lot of this variant; all others take none.
        Lots::for($variant, $line->lot);

        // Serial products move one unit of this variant per line; all others take none.
        $unit = StockUnits::for($variant, $line->unit);

        if ($unit !== null && ! $line->quantity->isEqualTo(1)) {
            throw InvalidStockUnit::oneUnitPerLine($unit->serial_number, (string) $line->quantity);
        }

        $line->quantity->assertPositive()->assertPrecision($product->baseUnit->precision);

        if ($line->from->id === $line->to->id) {
            throw InvalidMovement::sameLocation();
        }

        if (! $line->from->usage->isProjected() && ! $line->to->usage->isProjected()) {
            throw InvalidMovement::noProjectedSide();
        }

        $this->assertAccepts($line->to);
    }

    private function assertAccepts(Location $location): void
    {
        $accepts = match ($location->usage) {
            LocationUsage::Internal => $location->is_active && $location->is_stockable,
            LocationUsage::Transit => $location->is_active,
            default => true, // virtual sinks (customers, scrap, ...) always accept
        };

        if (! $accepts) {
            throw InvalidMovement::locationNotAccepting($location->full_code);
        }
    }

    private function occurredAt(MovementBatch $batch): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $given = $batch->options->occurredAt;
        $at = $given ? CarbonImmutable::instance($given) : $now;

        if ($at->greaterThan($now->addMinute())) {
            throw InvalidMovement::inFuture();
        }

        if ($given && $at->lessThan($now->subMinutes(5)) && ! config('inventory.stock.allow_backdating')) {
            throw InvalidMovement::backdatingDisabled();
        }

        $lockDate = config('inventory.stock.lock_date');

        if (is_string($lockDate) && $lockDate !== '' && $at->lessThanOrEqualTo(CarbonImmutable::parse($lockDate)->endOfDay())) {
            throw InvalidMovement::beforeLockDate($lockDate);
        }

        return $at;
    }

    /**
     * Lock rows in the global order of spec §5.1: variants, then stock levels,
     * then (shared) the projected destination locations.
     */
    private function lock(MovementBatch $batch): LedgerContext
    {
        $variantIds = [];
        $levelKeys = [];
        $destinations = [];

        foreach ($batch->lines as $line) {
            $variantIds[$line->variant->id] = true;

            foreach ([$line->from, $line->to] as $location) {
                if ($location->usage->isProjected()) {
                    $levelKeys[LedgerContext::key($line->variant->id, $location->id, $line->lotKey())] = [$line->variant->id, $location->id, $line->lotKey()];
                }
            }

            if ($line->to->usage->isProjected()) {
                $destinations[$line->to->id] = true;
            }
        }

        $variantIds = array_keys($variantIds);
        sort($variantIds);

        $variantModel = Inventory::model('variant', Variant::class);
        $variants = $variantModel::query()->whereKey($variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();

        // Archived after validation, before the lock.
        foreach ($batch->lines as $line) {
            if (! isset($variants[$line->variant->id]) || ! $variants[$line->variant->id]->is_active) {
                throw InvalidMovement::nonStockable($line->variant->sku);
            }
        }

        $this->recheckProducts($batch);

        [$levels, $variantOnHand] = $this->lockLevels($variantIds, array_values($levelKeys));

        $this->lockDestinations(array_keys($destinations));

        return new LedgerContext($variants, $levels, $variantOnHand);
    }

    /**
     * The product may have been deactivated, or its tracking type changed,
     * after the line's models were loaded. Both hold the variant locks we now
     * have, so a locking read is final.
     */
    private function recheckProducts(MovementBatch $batch): void
    {
        $productIds = array_values(array_unique(array_map(fn (PlannedMovement $l) => $l->variant->product_id, $batch->lines)));
        sort($productIds);

        $products = Inventory::model('product', Product::class)::query()->withTrashed()
            ->whereKey($productIds)->orderBy('id')->sharedLock()->get()->keyBy('id');

        foreach ($batch->lines as $line) {
            $product = $products[$line->variant->product_id] ?? null;

            if ($product === null || $product->trashed() || ! $product->is_active) {
                throw InvalidMovement::nonStockable($line->variant->sku);
            }

            if ($product->tracking_type !== $line->variant->product->tracking_type) {
                throw InvalidMovement::trackingTypeChanged($line->variant->sku);
            }
        }
    }

    /**
     * Lock every level row of the variants, creating the missing ones this
     * posting needs.
     *
     * Rows are inserted (ignoring existing ones) BEFORE any FOR UPDATE on
     * stock_levels. Selecting first takes next-key gap locks, and two
     * postings creating rows for different variants in the same index gap
     * then deadlock on their inserts. Inserting first is safe for existing
     * rows: the shared locks INSERT IGNORE takes on them cannot be contended,
     * because every writer of a variant's levels holds that variant's lock.
     *
     * All rows are locked (not only the touched ones) so the variant totals
     * used by global costing are a current read: under MySQL REPEATABLE READ a
     * plain SELECT would read the transaction snapshot. The sum is done in PHP
     * because Postgres forbids FOR UPDATE with aggregates. stock_levels only
     * holds projected locations, so every row counts.
     *
     * @param  list<int>  $variantIds
     * @param  list<array{0: int, 1: int, 2: int}>  $keys  Variant, location, lot key.
     * @return array{0: array<string, StockLevel>, 1: array<int, BigDecimal>}
     */
    private function lockLevels(array $variantIds, array $keys): array
    {
        $levelModel = Inventory::model('stock_level', StockLevel::class);
        $now = now();

        $levelModel::query()->insertOrIgnore(array_map(fn (array $k) => [
            'variant_id' => $k[0],
            'location_id' => $k[1],
            'lot_id' => $k[2] === 0 ? null : $k[2],
            'lot_key' => $k[2],
            'on_hand' => '0',
            'reserved' => '0',
            'created_at' => $now,
            'updated_at' => $now,
        ], $keys));

        $rows = $this->selectLevels($variantIds);

        $onHand = array_fill_keys($variantIds, BigDecimal::zero());
        $levels = [];

        foreach ($rows as $row) {
            $onHand[$row->variant_id] = $onHand[$row->variant_id]->plus($row->on_hand);
        }

        foreach ($keys as [$variantId, $locationId, $lotKey]) {
            $key = LedgerContext::key($variantId, $locationId, $lotKey);
            $levels[$key] = $rows[$key];
        }

        return [$levels, $onHand];
    }

    /**
     * @param  list<int>  $variantIds
     * @return array<string, StockLevel> By LedgerContext::key().
     */
    private function selectLevels(array $variantIds): array
    {
        $levelModel = Inventory::model('stock_level', StockLevel::class);

        $rows = $levelModel::query()
            ->whereIn('variant_id', $variantIds)
            ->orderBy('variant_id')->orderBy('location_id')->orderBy('lot_key')
            ->lockForUpdate()
            ->get();

        $levels = [];

        foreach ($rows as $row) {
            $levels[LedgerContext::key($row->variant_id, $row->location_id, $row->lot_key)] = $row;
        }

        return $levels;
    }

    /**
     * Re-read projected destinations under a shared lock: blocks a concurrent
     * ArchiveLocation (which locks the row for update) until this posting
     * commits, and sees an archive that committed first.
     *
     * @param  list<int>  $locationIds
     */
    private function lockDestinations(array $locationIds): void
    {
        if ($locationIds === []) {
            return;
        }

        sort($locationIds);

        $locationModel = Inventory::model('location', Location::class);
        $fresh = $locationModel::query()->whereKey($locationIds)->orderBy('id')->sharedLock()->get();

        foreach ($fresh as $location) {
            $this->assertAccepts($location);
        }
    }

    /**
     * Invariant §5.3 #4: expired lots cannot be issued. Every other way out
     * (scrap, adjustment, transfer, reversal) stays open, so expired stock can
     * be cleared. Reads the lots again: the expiry date may have changed.
     */
    private function assertNotExpired(MovementBatch $batch, CarbonImmutable $occurredAt): void
    {
        if ($batch->type !== MovementType::Issue || config('inventory.lots.allow_expired_issue')) {
            return;
        }

        $lotIds = [];

        foreach ($batch->lines as $line) {
            if ($line->lot !== null) {
                $lotIds[$line->lot->id] = $line->variant->sku;
            }
        }

        if ($lotIds === []) {
            return;
        }

        $lots = Inventory::model('lot', Lot::class)::query()->whereKey(array_keys($lotIds))->orderBy('id')->sharedLock()->get();

        foreach ($lots as $lot) {
            if ($lot->isExpiredOn($occurredAt)) {
                throw LotExpired::on($lot->code, $lotIds[$lot->id], (string) $lot->expires_at?->toDateString());
            }
        }
    }

    /** Invariant §5.3 #6 on every level this posting lowered. */
    private function assertBalances(LedgerContext $context): void
    {
        $allowNegative = (bool) config('inventory.stock.allow_negative');
        $enforceAvailable = (bool) config('inventory.stock.enforce_available');

        foreach ($context->decreasedLevels() as $level) {
            $onHand = BigDecimal::of($level->on_hand);
            $location = $level->location;
            $sku = $context->variant($level->variant_id)->sku;

            // Transit can never go negative: it only holds what was shipped.
            if ($onHand->isNegative() && (! $allowNegative || $location->usage === LocationUsage::Transit)) {
                throw InsufficientStock::at($sku, $location->full_code, (string) $onHand);
            }

            $available = $onHand->minus($level->reserved);

            if ($enforceAvailable && $available->isNegative()) {
                throw InsufficientAvailableStock::at($sku, $location->full_code, (string) $available);
            }
        }
    }

    /**
     * The batch posted under an idempotency key, if any. Pass locking after a
     * unique violation: a shared-lock read sees the row the other request
     * committed, where a plain read under REPEATABLE READ may not. The first
     * lookup stays a plain read, since a shared gap lock on a missing key
     * followed by the insert would deadlock two concurrent retries.
     */
    public function findByKey(string $key, bool $locking = false): ?StockMovementBatch
    {
        $model = Inventory::model('stock_movement_batch', StockMovementBatch::class);

        return $model::query()->where('idempotency_key', $key)->when($locking, fn ($q) => $q->sharedLock())->first();
    }

    private function replay(StockMovementBatch $existing, string $key, string $hash): PostedBatch
    {
        if ($existing->payload_hash !== $hash) {
            throw IdempotencyKeyConflict::forKey($key);
        }

        return new PostedBatch($existing, $existing->movements()->orderBy('id')->get(), replayed: true);
    }
}
