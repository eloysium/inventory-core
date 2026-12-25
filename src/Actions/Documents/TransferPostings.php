<?php

namespace Eloysium\Inventory\Actions\Documents;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Costing\Costs;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\TransferResolution;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockTransfer;
use Eloysium\Inventory\Models\StockTransferLine;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Rounding;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the batches of a transfer's legs. Value travels with the stock:
 * the receive and resolve legs carry their share of the cost the ship leg
 * took out, so nothing is revalued in transit.
 *
 * @internal
 */
final class TransferPostings
{
    public static function twoStep(): bool
    {
        return (bool) config('inventory.transfers.two_step', true);
    }

    public static function ship(StockTransfer $transfer, PostingOptions $options): MovementBatch
    {
        // A retry rebuilds the leg as it was shipped, even if the config changed since.
        $viaTransit = $transfer->ship_batch_id !== null ? self::shippedViaTransit($transfer) : self::twoStep();
        $to = $viaTransit ? Location::system(LocationUsage::Transit) : $transfer->toLocation;
        $lines = [];

        foreach (self::lines($transfer) as $line) {
            $lines[] = new PlannedMovement(
                variant: $line->variant,
                from: $transfer->fromLocation,
                to: $to,
                quantity: Quantity::of($line->quantity),
                source: $line,
                lot: $line->lot,
                unit: $line->stockUnit,
            );
        }

        return new MovementBatch(MovementType::Transfer, $lines, self::options($transfer, $options));
    }

    /** @param  array<int, Quantity>  $received  Received quantity per line id; lines with zero are left out. */
    public static function receive(StockTransfer $transfer, array $received, PostingOptions $options): MovementBatch
    {
        $transit = Location::system(LocationUsage::Transit);
        $shipCosts = self::shipCosts($transfer);
        $lines = [];

        foreach (self::lines($transfer) as $line) {
            $quantity = $received[$line->id] ?? Quantity::zero();

            if (! $quantity->isPositive()) {
                continue;
            }

            $lines[] = new PlannedMovement(
                variant: $line->variant,
                from: $transit,
                to: $transfer->toLocation,
                quantity: $quantity,
                presetTotalCost: self::share($shipCosts[$line->id], $line, $quantity),
                source: $line,
                lot: $line->lot,
                unit: $line->stockUnit,
            );
        }

        return new MovementBatch(MovementType::Transfer, $lines, self::options($transfer, $options));
    }

    /** Moves what was shipped but not received: back to the source, or written off. */
    public static function resolve(StockTransfer $transfer, TransferResolution $resolution, PostingOptions $options): MovementBatch
    {
        $transit = Location::system(LocationUsage::Transit);
        $to = $resolution === TransferResolution::Return ? $transfer->fromLocation : Location::system(LocationUsage::Adjustment);
        $shipCosts = self::shipCosts($transfer);
        $lines = [];

        foreach (self::lines($transfer) as $line) {
            // A transfer is resolved once, from discrepancy; this is also how a retry rebuilds it.
            $remaining = Quantity::of($line->quantity)->minus($line->quantity_received);

            if (! $remaining->isPositive()) {
                continue;
            }

            // The remainder of the ship cost, so receive + resolve add up exactly.
            $receivedCost = self::share($shipCosts[$line->id], $line, Quantity::of($line->quantity_received));

            $lines[] = new PlannedMovement(
                variant: $line->variant,
                from: $transit,
                to: $to,
                quantity: $remaining,
                presetTotalCost: $shipCosts[$line->id]->minus($receivedCost),
                source: $line,
                lot: $line->lot,
                unit: $line->stockUnit,
            );
        }

        $type = $resolution === TransferResolution::Return ? MovementType::Transfer : MovementType::Adjustment;

        return new MovementBatch($type, $lines, self::options($transfer, $options));
    }

    private static function shippedViaTransit(StockTransfer $transfer): bool
    {
        return (int) self::shipMovements($transfer)->first()?->to_location_id === Location::system(LocationUsage::Transit)->id;
    }

    /**
     * The movements of the ship leg. They were committed together and never
     * change, so a plain read finds all of them, or none when a caller's
     * snapshot is older. Only then lock: when the batch is the newest, that
     * blocks every other posting on MySQL.
     *
     * @return Collection<int, StockMovement>
     */
    private static function shipMovements(StockTransfer $transfer): Collection
    {
        $query = Inventory::model('stock_movement', StockMovement::class)::query()->where('batch_id', $transfer->ship_batch_id);
        $movements = $query->get();

        return $movements->isEmpty() ? $query->sharedLock()->get() : $movements;
    }

    public static function outstanding(StockTransferLine $line): Quantity
    {
        return Quantity::of($line->quantity)->minus($line->quantity_received)->minus($line->quantity_resolved);
    }

    /**
     * The transfer's lines, in order, with the transfer locked. In our own
     * transaction a plain read is current then. A caller's may have an older
     * snapshot, so it has to lock; on MySQL that also locks the gap where new
     * transfers insert their lines.
     *
     * @return Collection<int, StockTransferLine>
     */
    public static function lines(StockTransfer $transfer): Collection
    {
        return $transfer->lines()->with(['variant.product.baseUnit', 'lot', 'stockUnit'])
            ->when(DB::transactionLevel() > 1, fn ($q) => $q->sharedLock())->get()->sortBy('id')->values();
    }

    /** @return array<int, BigDecimal> Ship leg total cost per transfer line id. */
    private static function shipCosts(StockTransfer $transfer): array
    {
        if ($transfer->ship_batch_id === null) {
            throw DocumentStateInvalid::expected($transfer->number, 'shipped', $transfer->status->value);
        }

        $costs = [];

        foreach (self::shipMovements($transfer) as $movement) {
            $costs[(int) $movement->source_id] = BigDecimal::of($movement->total_cost);
        }

        return $costs;
    }

    private static function share(BigDecimal $total, StockTransferLine $line, Quantity $quantity): BigDecimal
    {
        return Costs::round($total->multipliedBy($quantity->toBigDecimal())->dividedBy($line->quantity, Costs::scale() + 6, Rounding::halfUp()));
    }

    private static function options(StockTransfer $transfer, PostingOptions $options): PostingOptions
    {
        return new PostingOptions(
            idempotencyKey: $options->idempotencyKey,
            occurredAt: $options->occurredAt,
            reason: $options->reason ?? $transfer->reason,
            notes: $options->notes ?? $transfer->notes,
            meta: $options->meta,
            source: $transfer,
        );
    }
}
