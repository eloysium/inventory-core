<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Enums\TransferStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\BatchReverser;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Models\StockTransfer;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a draft transfer, or one still in transit by reversing its ship
 * leg (the stock goes back to the source). Once anything was received, use
 * ReverseTransfer.
 */
final class CancelTransfer
{
    /** Checking serial units takes index gap locks on MySQL, which can deadlock with a neighbouring reversal. */
    private const ATTEMPTS = 3;

    public function __construct(private readonly BatchReverser $reverser) {}

    public function __invoke(StockTransfer $transfer, ?string $reason = null): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $reason): StockTransfer {
            $model = Inventory::model('stock_transfer', StockTransfer::class);
            $locked = $model::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === TransferStatus::InTransit) {
                $ship = Inventory::model('stock_movement_batch', StockMovementBatch::class)::query()->findOrFail($locked->ship_batch_id);
                $this->reverser->reverse($ship, $reason, $locked);
            } elseif ($locked->status !== TransferStatus::Draft) {
                throw DocumentStateInvalid::expected($locked->number, 'draft or in_transit', $locked->status->value);
            }

            $locked->status = TransferStatus::Cancelled;
            $locked->save();

            return $transfer->setRawAttributes($locked->getAttributes(), true);
        }, self::ATTEMPTS);
    }
}
