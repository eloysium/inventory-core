<?php

namespace Eloysium\Inventory\Actions\Stock;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Actions\Catalog\CreateLot;
use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Data\StockMoveData;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Exceptions\InvalidLot;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Guards\StockCountFreezeGuard;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\PostedBatch;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Lots;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Resolve;
use Illuminate\Support\Facades\DB;

/**
 * Shared single-line posting used by the ad-hoc stock Actions.
 */
final class StockMover
{
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly StockLedger $ledger,
        private readonly CreateLot $createLot,
    ) {}

    public function post(MovementType $type, StockMoveData $data, Location $from, Location $to): PostedBatch
    {
        $variant = Resolve::variant($data->variant);
        $key = $data->options->idempotencyKey;

        // A retry finds the lot its first attempt used, even if it was edited since.
        if ($key !== null && ($existing = $this->ledger->findByKey($key))) {
            $lot = Lots::replayed($variant, $data->lot, $existing->movements()->with('lot')->orderBy('id')->first()?->lot);

            return $this->ledger->post($this->batch($type, $data, $variant, $from, $to, $lot));
        }

        $new = $type === MovementType::Receipt ? $this->newLot($variant, $data->lot) : null;

        if ($new === null) {
            return $this->ledger->post($this->batch($type, $data, $variant, $from, $to, Lots::for($variant, $data->lot)));
        }

        // Lot and receipt succeed or fail together. This is now the outermost
        // transaction (unless the caller has one), so it does the retrying.
        return DB::transaction(function () use ($type, $data, $variant, $from, $to, $new): PostedBatch {
            // Creating the lot locks the variant; frozen counts come first (spec §5.1).
            StockCountFreezeGuard::lockFreezes([$from, $to]);

            return $this->ledger->post($this->batch($type, $data, $variant, $from, $to, $this->firstOrCreate($variant, $new)));
        }, self::ATTEMPTS);
    }

    /** What to create, when a receipt names a lot the variant doesn't have yet. */
    private function newLot(Variant $variant, Lot|LotData|int|string|null $lot): ?LotData
    {
        if (! Lots::required($variant, $lot) || $lot instanceof Lot || is_int($lot) || Lots::find($variant, $lot) !== null) {
            return null;
        }

        return $lot instanceof LotData ? $lot : new LotData($lot);
    }

    private function firstOrCreate(Variant $variant, LotData $data): Lot
    {
        try {
            return ($this->createLot)($variant, $data);
        } catch (InvalidLot $e) {
            // Another receipt created it first. Locking read: our snapshot may predate it.
            return Lots::find($variant, $data, locking: true) ?? throw $e;
        }
    }

    private function batch(MovementType $type, StockMoveData $data, Variant $variant, Location $from, Location $to, ?Lot $lot): MovementBatch
    {
        return new MovementBatch($type, [
            new PlannedMovement(
                variant: $variant,
                from: $from,
                to: $to,
                quantity: Quantity::of($data->quantity),
                unitCost: $data->unitCost === null ? null : BigDecimal::of($data->unitCost),
                lot: $lot,
            ),
        ], $data->options);
    }

    public static function internal(Location|int $location): Location
    {
        $location = Resolve::location($location);

        if ($location->usage !== LocationUsage::Internal) {
            throw InvalidMovement::wrongLocationUsage($location->full_code, 'physical (internal)');
        }

        return $location;
    }
}
