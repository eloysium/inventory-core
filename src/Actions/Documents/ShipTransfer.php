<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\TransferStatus;
use Eloysium\Inventory\Events\TransferReceived;
use Eloysium\Inventory\Events\TransferShipped;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\StockTransfer;
use Illuminate\Support\Facades\DB;

/**
 * Ships a draft transfer. With transfers.two_step (default) the stock moves
 * to Transit and the transfer is in_transit; otherwise it moves straight to
 * the destination and the transfer is received.
 */
final class ShipTransfer
{
    private const ATTEMPTS = 3;

    public function __construct(private readonly StockLedger $ledger) {}

    public function __invoke(StockTransfer $transfer, PostingOptions $options = new PostingOptions): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $options): StockTransfer {
            $model = Inventory::model('stock_transfer', StockTransfer::class);
            $locked = $model::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== TransferStatus::Draft) {
                if (Replay::matches($locked->ship_batch_id, $options, fn () => TransferPostings::ship($locked, $options))) {
                    return $transfer->setRawAttributes($locked->getAttributes(), true);
                }

                throw DocumentStateInvalid::expected($locked->number, 'draft', $locked->status->value);
            }

            $posted = $this->ledger->post(TransferPostings::ship($locked, $options));
            $twoStep = TransferPostings::twoStep();

            $locked->ship_batch_id = $posted->batch->id;
            $locked->shipped_at = now();
            $locked->status = $twoStep ? TransferStatus::InTransit : TransferStatus::Received;

            if (! $twoStep) {
                $locked->received_at = $locked->shipped_at;

                foreach (TransferPostings::lines($locked) as $line) {
                    $line->update(['quantity_received' => $line->quantity]);
                }
            }

            $locked->last_idempotency_key = $options->idempotencyKey;
            $locked->save();

            event(new TransferShipped($locked));

            if (! $twoStep) {
                event(new TransferReceived($locked));
            }

            return $transfer->setRawAttributes($locked->getAttributes(), true);
        }, self::ATTEMPTS);
    }
}
