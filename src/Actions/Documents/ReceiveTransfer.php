<?php

namespace Eloysium\Inventory\Actions\Documents;

use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\TransferStatus;
use Eloysium\Inventory\Events\TransferReceived;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\StockTransfer;
use Eloysium\Inventory\Support\Quantity;
use Illuminate\Support\Facades\DB;

/**
 * Receives an in-transit transfer at its destination. Pass the received
 * quantity per line id, or null to receive everything shipped. A line given
 * less than it shipped (or left out of the map) puts the transfer in
 * discrepancy, to be settled with ResolveTransferDiscrepancy.
 */
final class ReceiveTransfer
{
    private const ATTEMPTS = 3;

    public function __construct(private readonly StockLedger $ledger) {}

    /** @param  array<int, string|int>|null  $received  Quantity received per transfer line id. */
    public function __invoke(StockTransfer $transfer, ?array $received = null, PostingOptions $options = new PostingOptions): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $received, $options): StockTransfer {
            $model = Inventory::model('stock_transfer', StockTransfer::class);
            $locked = $model::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            $quantities = $this->quantities($locked, $received);

            if ($locked->status !== TransferStatus::InTransit) {
                if (Replay::matches($locked->receive_batch_id, $options, fn () => TransferPostings::receive($locked, $quantities, $options), $locked->last_idempotency_key)) {
                    return $transfer->setRawAttributes($locked->getAttributes(), true);
                }

                throw DocumentStateInvalid::expected($locked->number, 'in_transit', $locked->status->value);
            }

            $batch = TransferPostings::receive($locked, $quantities, $options);

            // Nothing arrived at all: no movement, the whole shipment is a discrepancy.
            $locked->receive_batch_id = $batch->lines === [] ? null : $this->ledger->post($batch)->batch->id;
            $short = false;

            foreach (TransferPostings::lines($locked) as $line) {
                $quantity = $quantities[$line->id];
                $line->update(['quantity_received' => (string) $quantity]);
                $short = $short || $quantity->compareTo($line->quantity) < 0;
            }

            $locked->received_at = now();
            $locked->last_idempotency_key = $options->idempotencyKey;
            $locked->status = $short ? TransferStatus::Discrepancy : TransferStatus::Received;
            $locked->save();

            event(new TransferReceived($locked));

            return $transfer->setRawAttributes($locked->getAttributes(), true);
        }, self::ATTEMPTS);
    }

    /**
     * @param  array<int, string|int>|null  $received
     * @return array<int, Quantity>
     */
    private function quantities(StockTransfer $transfer, ?array $received): array
    {
        $lines = TransferPostings::lines($transfer)->keyBy('id');

        foreach (array_keys($received ?? []) as $lineId) {
            if (! $lines->has($lineId)) {
                throw DocumentStateInvalid::lineNotOnDocument($transfer->number, (int) $lineId);
            }
        }

        $quantities = [];

        foreach ($lines as $id => $line) {
            $quantity = $received === null
                ? Quantity::of($line->quantity)
                : Quantity::of($received[$id] ?? 0)->assertPrecision($line->variant->product->baseUnit->precision);

            if ($quantity->isNegative()) {
                throw InvalidQuantity::notPositive((string) $quantity);
            }

            if ($quantity->compareTo($line->quantity) > 0) {
                throw InvalidQuantity::exceeds((string) $quantity, (string) $line->quantity);
            }

            $quantities[$id] = $quantity;
        }

        return $quantities;
    }
}
