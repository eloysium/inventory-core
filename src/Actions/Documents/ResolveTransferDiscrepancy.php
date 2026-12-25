<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\TransferResolution;
use Eloysium\Inventory\Enums\TransferStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\StockTransfer;
use Eloysium\Inventory\Support\Quantity;
use Illuminate\Support\Facades\DB;

/**
 * Settles what a transfer shipped but did not receive: Return moves it back
 * to the source, Loss writes it off to Inventory Adjustment (reason defaults
 * to "lost"). The transfer is then received.
 */
final class ResolveTransferDiscrepancy
{
    private const ATTEMPTS = 3;

    public function __construct(private readonly StockLedger $ledger) {}

    public function __invoke(StockTransfer $transfer, TransferResolution $resolution, PostingOptions $options = new PostingOptions): StockTransfer
    {
        if ($resolution === TransferResolution::Loss && $options->reason === null) {
            $options = new PostingOptions($options->idempotencyKey, $options->occurredAt, 'lost', $options->notes, $options->meta, $options->source);
        }

        return DB::transaction(function () use ($transfer, $resolution, $options): StockTransfer {
            $model = Inventory::model('stock_transfer', StockTransfer::class);
            $locked = $model::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== TransferStatus::Discrepancy) {
                if (Replay::matches($locked->resolve_batch_id, $options, fn () => TransferPostings::resolve($locked, $resolution, $options))) {
                    return $transfer->setRawAttributes($locked->getAttributes(), true);
                }

                throw DocumentStateInvalid::expected($locked->number, 'discrepancy', $locked->status->value);
            }

            $posted = $this->ledger->post(TransferPostings::resolve($locked, $resolution, $options));

            foreach (TransferPostings::lines($locked) as $line) {
                $line->update(['quantity_resolved' => (string) Quantity::of($line->quantity)->minus($line->quantity_received)]);
            }

            $locked->resolve_batch_id = $posted->batch->id;
            $locked->resolution = $resolution;
            $locked->status = TransferStatus::Received;
            $locked->last_idempotency_key = $options->idempotencyKey;
            $locked->save();

            return $transfer->setRawAttributes($locked->getAttributes(), true);
        }, self::ATTEMPTS);
    }
}
