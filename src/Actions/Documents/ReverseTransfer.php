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
 * Reverses a received (or discrepant) transfer as a whole, in one
 * transaction: the resolve leg, then the receive leg, then the ship leg
 * (spec §4.3). The stock ends where it started.
 */
final class ReverseTransfer
{
    public function __construct(private readonly BatchReverser $reverser) {}

    public function __invoke(StockTransfer $transfer, ?string $reason = null): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $reason): StockTransfer {
            $model = Inventory::model('stock_transfer', StockTransfer::class);
            $locked = $model::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [TransferStatus::Received, TransferStatus::Discrepancy], true)) {
                throw DocumentStateInvalid::expected($locked->number, 'received or discrepancy', $locked->status->value);
            }

            $batches = Inventory::model('stock_movement_batch', StockMovementBatch::class);

            foreach ([$locked->resolve_batch_id, $locked->receive_batch_id, $locked->ship_batch_id] as $batchId) {
                if ($batchId !== null) {
                    $this->reverser->reverse($batches::query()->findOrFail($batchId), $reason, $locked);
                }
            }

            $locked->status = TransferStatus::Reversed;
            $locked->save();

            return $transfer->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
