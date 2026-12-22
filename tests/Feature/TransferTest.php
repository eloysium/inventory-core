<?php

use Eloysium\Inventory\Actions\Catalog\ArchiveProduct;
use Eloysium\Inventory\Actions\Catalog\ArchiveVariant;
use Eloysium\Inventory\Actions\Catalog\CreateVariant;
use Eloysium\Inventory\Actions\Catalog\UpdateVariant;
use Eloysium\Inventory\Actions\Documents\CancelTransfer;
use Eloysium\Inventory\Actions\Documents\CreateTransfer;
use Eloysium\Inventory\Actions\Documents\ReceiveTransfer;
use Eloysium\Inventory\Actions\Documents\ResolveTransferDiscrepancy;
use Eloysium\Inventory\Actions\Documents\ReverseTransfer;
use Eloysium\Inventory\Actions\Documents\ShipTransfer;
use Eloysium\Inventory\Actions\Stock\ReverseMovementBatch;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Data\VariantData;
use Eloysium\Inventory\Data\TransferData;
use Eloysium\Inventory\Data\TransferLineData;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\TransferResolution;
use Eloysium\Inventory\Enums\TransferStatus;
use Eloysium\Inventory\Events\TransferReceived;
use Eloysium\Inventory\Events\TransferShipped;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Exceptions\InsufficientStock;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Ledger\LevelRebuilder;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Models\StockTransfer;
use Eloysium\Inventory\Tests\Fixtures\Stock;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->a = Stock::variant();
    $this->b = Stock::variant(['name' => 'Gadget']);
    $this->wh1 = Stock::location('WH1');
    $this->wh2 = Stock::location('WH2');
    $this->transit = Location::system(LocationUsage::Transit);
    Stock::receive($this->a, $this->wh1, 10, '4');
    Stock::receive($this->b, $this->wh1, 6, '3');
});

function transfer($test, array $lines = null): StockTransfer
{
    return app(CreateTransfer::class)(new TransferData($test->wh1, $test->wh2, $lines ?? [
        new TransferLineData($test->a, 4),
        new TransferLineData($test->b, 2),
    ], 'restock'));
}

function lineOf(StockTransfer $t, $variant)
{
    return $t->lines()->where('variant_id', $variant->id)->first();
}

it('ships to transit and receives at the destination', function () {
    Event::fake([TransferShipped::class, TransferReceived::class]);
    $t = transfer($this);
    expect($t->number)->toBe('TRF-000001')->and($t->status)->toBe(TransferStatus::Draft);

    app(ShipTransfer::class)($t);

    expect($t->status)->toBe(TransferStatus::InTransit)
        ->and(Stock::onHand($this->a, $this->wh1))->toBe('6.000000')
        ->and(Stock::onHand($this->a, $this->transit))->toBe('4.000000')
        ->and(Stock::onHand($this->a, $this->wh2))->toBe('0.000000');

    app(ReceiveTransfer::class)($t);

    expect($t->status)->toBe(TransferStatus::Received)
        ->and(Stock::onHand($this->a, $this->transit))->toBe('0.000000')
        ->and(Stock::onHand($this->a, $this->wh2))->toBe('4.000000')
        ->and(Stock::onHand($this->b, $this->wh2))->toBe('2.000000')
        ->and(lineOf($t, $this->a)->quantity_received)->toBe('4.000000');

    // Each movement points at its transfer line; value travels unchanged.
    $legs = StockMovement::query()->where('source_id', lineOf($t, $this->a)->id)->orderBy('id')->get();
    expect($legs)->toHaveCount(2)
        ->and($legs->pluck('total_cost')->all())->toBe(['16.000000', '16.000000']);

    Event::assertDispatched(TransferShipped::class);
    Event::assertDispatched(TransferReceived::class);
});

it('settles a short receipt by returning the rest to the source', function () {
    $t = transfer($this);
    app(ShipTransfer::class)($t);
    app(ReceiveTransfer::class)($t, [lineOf($t, $this->a)->id => '3', lineOf($t, $this->b)->id => 2]);

    expect($t->status)->toBe(TransferStatus::Discrepancy)
        ->and(Stock::onHand($this->a, $this->transit))->toBe('1.000000');

    app(ResolveTransferDiscrepancy::class)($t, TransferResolution::Return);

    expect($t->status)->toBe(TransferStatus::Received)
        ->and($t->resolution)->toBe(TransferResolution::Return)
        ->and(lineOf($t, $this->a)->quantity_resolved)->toBe('1.000000')
        ->and(Stock::onHand($this->a, $this->transit))->toBe('0.000000')
        ->and(Stock::onHand($this->a, $this->wh1))->toBe('7.000000')
        ->and(Stock::onHand($this->a, $this->wh2))->toBe('3.000000');
});

it('writes off what never arrived as a loss with a reason', function () {
    $t = transfer($this);
    app(ShipTransfer::class)($t);
    app(ReceiveTransfer::class)($t, []); // nothing arrived

    expect($t->status)->toBe(TransferStatus::Discrepancy)->and($t->receive_batch_id)->toBeNull();

    app(ResolveTransferDiscrepancy::class)($t, TransferResolution::Loss);

    $loss = StockMovement::query()->where('batch_id', $t->resolve_batch_id)->get();
    expect($loss->pluck('type')->unique()->all())->toBe([MovementType::Adjustment])
        ->and($loss->pluck('reason')->unique()->all())->toBe(['lost'])
        ->and($loss->firstWhere('variant_id', $this->a->id)->total_cost)->toBe('16.000000')
        ->and(Stock::onHand($this->a, $this->transit))->toBe('0.000000')
        ->and(Stock::onHand($this->a, $this->wh1))->toBe('6.000000');
});

it('splits the shipped value exactly between received and resolved', function () {
    Stock::receive($this->a, $this->wh1, 1, '5'); // average becomes 49 / 11
    $t = transfer($this, [new TransferLineData($this->a, 3)]);
    app(ShipTransfer::class)($t);
    app(ReceiveTransfer::class)($t, [lineOf($t, $this->a)->id => 1]);
    app(ResolveTransferDiscrepancy::class)($t, TransferResolution::Loss);

    $line = lineOf($t, $this->a);
    $costs = StockMovement::query()->where('source_id', $line->id)->orderBy('id')->pluck('total_cost')->all();

    expect(bcadd($costs[1], $costs[2], 6))->toBe($costs[0]);
});

it('moves straight to the destination when two-step transfers are off', function () {
    config(['inventory.transfers.two_step' => false]);
    Event::fake([TransferShipped::class, TransferReceived::class]);
    $t = transfer($this);

    app(ShipTransfer::class)($t);

    expect($t->status)->toBe(TransferStatus::Received)
        ->and($t->received_at)->not->toBeNull()
        ->and(Stock::onHand($this->a, $this->wh2))->toBe('4.000000')
        ->and(Stock::onHand($this->a, $this->transit))->toBe('0.000000')
        ->and(lineOf($t, $this->a)->quantity_received)->toBe('4.000000');
    Event::assertDispatched(TransferReceived::class);

    app(ReverseTransfer::class)($t);
    expect(Stock::onHand($this->a, $this->wh1))->toBe('10.000000');
});

it('cancels drafts and in-transit transfers, not received ones', function () {
    $draft = transfer($this);
    app(CancelTransfer::class)($draft);
    expect($draft->status)->toBe(TransferStatus::Cancelled);

    $t = transfer($this);
    app(ShipTransfer::class)($t);
    app(CancelTransfer::class)($t, 'wrong truck');

    expect($t->status)->toBe(TransferStatus::Cancelled)
        ->and(Stock::onHand($this->a, $this->wh1))->toBe('10.000000')
        ->and(Stock::onHand($this->a, $this->transit))->toBe('0.000000');

    $done = transfer($this);
    app(ShipTransfer::class)($done);
    app(ReceiveTransfer::class)($done);
    expect(fn () => app(CancelTransfer::class)($done))->toThrow(DocumentStateInvalid::class);
});

it('reverses a whole transfer, leg by leg, back to where it started', function () {
    $t = transfer($this);
    app(ShipTransfer::class)($t);
    app(ReceiveTransfer::class)($t, [lineOf($t, $this->a)->id => 1, lineOf($t, $this->b)->id => 2]);
    app(ResolveTransferDiscrepancy::class)($t, TransferResolution::Loss);

    // A single leg cannot be reversed on its own.
    expect(fn () => app(ReverseMovementBatch::class)(StockMovementBatch::query()->find($t->ship_batch_id)))->toThrow(DocumentStateInvalid::class);

    app(ReverseTransfer::class)($t, 'entered by mistake');

    expect($t->status)->toBe(TransferStatus::Reversed)
        ->and(Stock::onHand($this->a, $this->wh1))->toBe('10.000000')
        ->and(Stock::onHand($this->b, $this->wh1))->toBe('6.000000')
        ->and(Stock::onHand($this->a, $this->wh2))->toBe('0.000000')
        ->and(Stock::onHand($this->a, $this->transit))->toBe('0.000000')
        ->and(app(LevelRebuilder::class)->drift())->toBe([]);

    expect(fn () => app(ReverseTransfer::class)($t))->toThrow(DocumentStateInvalid::class);
});

it('validates transfers and receipts', function () {
    expect(fn () => app(CreateTransfer::class)(new TransferData($this->wh1, $this->wh1, [new TransferLineData($this->a, 1)])))
        ->toThrow(InvalidMovement::class);
    expect(fn () => app(CreateTransfer::class)(new TransferData($this->wh1, $this->wh2, [])))
        ->toThrow(DocumentStateInvalid::class);
    expect(fn () => app(CreateTransfer::class)(new TransferData($this->wh1, $this->transit, [new TransferLineData($this->a, 1)])))
        ->toThrow(InvalidMovement::class);

    $tooMuch = transfer($this, [new TransferLineData($this->a, 11)]);
    expect(fn () => app(ShipTransfer::class)($tooMuch))->toThrow(InsufficientStock::class);
    expect($tooMuch->fresh()->status)->toBe(TransferStatus::Draft);

    $t = transfer($this);
    app(ShipTransfer::class)($t);
    expect(fn () => app(ReceiveTransfer::class)($t, [lineOf($t, $this->a)->id => 5]))->toThrow(InvalidQuantity::class);
    expect(fn () => app(ReceiveTransfer::class)($t, [999999 => 1]))->toThrow(DocumentStateInvalid::class);
    expect(fn () => app(ResolveTransferDiscrepancy::class)($t, TransferResolution::Return))->toThrow(DocumentStateInvalid::class);
});

it('returns the transfer when a ship or receive is retried with the same key', function () {
    $t = transfer($this);
    $ship = new PostingOptions(idempotencyKey: 'ship-1');

    app(ShipTransfer::class)($t, $ship);
    app(ShipTransfer::class)(StockTransfer::query()->find($t->id), $ship);

    $received = [lineOf($t, $this->a)->id => 4, lineOf($t, $this->b)->id => 2];
    $receive = new PostingOptions(idempotencyKey: 'recv-1');
    app(ReceiveTransfer::class)($t, $received, $receive);
    app(ReceiveTransfer::class)(StockTransfer::query()->find($t->id), $received, $receive);

    expect(Stock::onHand($this->a, $this->wh2))->toBe('4.000000')
        ->and(Stock::onHand($this->a, $this->wh1))->toBe('6.000000');

    expect(fn () => app(ReceiveTransfer::class)($t, [lineOf($t, $this->a)->id => 3, lineOf($t, $this->b)->id => 2], $receive))
        ->toThrow(IdempotencyKeyConflict::class);
});

it('carries the shipped value into the destination average in location scope', function () {
    config(['inventory.costing.scope' => 'location']);
    $v = Stock::variant(['name' => 'Scoped']);
    Stock::receive($v, $this->wh1, 10, '5');
    Stock::receive($v, $this->wh2, 10, '9');

    $t = transfer($this, [new TransferLineData($v, 5)]);
    app(ShipTransfer::class)($t);
    app(ReceiveTransfer::class)($t);

    $level = StockLevel::query()->where('variant_id', $v->id)->where('location_id', $this->wh2->id)->first();

    // (10 x 9 + 5 x 5) / 15
    expect($level->average_cost)->toBe('7.666667');
});

it('refuses to archive or deactivate a variant while its stock is in transit', function () {
    $extra = app(CreateVariant::class)($this->a->product, new VariantData(name: 'Blue'));
    Stock::receive($extra, $this->wh1, 2, '4');
    $t = transfer($this, [new TransferLineData($extra, 2)]);
    app(ShipTransfer::class)($t);

    expect(fn () => app(ArchiveVariant::class)($extra->fresh()))->toThrow(InvalidProduct::class)
        ->and(fn () => app(UpdateVariant::class)($extra->fresh(), ['is_active' => false]))->toThrow(InvalidProduct::class)
        ->and(fn () => app(ArchiveProduct::class)($this->a->product->fresh()))->toThrow(InvalidProduct::class)
        ->and($extra->fresh()->is_active)->toBeTrue();

    app(ReceiveTransfer::class)($t);
    Stock::issue($extra, $this->wh2, 2);
    app(ArchiveVariant::class)($extra->fresh());

    expect($extra->fresh()->trashed())->toBeTrue();
});

it('replays retries of a receipt that moved nothing and of a ship after a config change', function () {
    $t = transfer($this);
    $ship = new PostingOptions(idempotencyKey: 'ship-x');
    app(ShipTransfer::class)($t, $ship);

    config(['inventory.transfers.two_step' => false]);
    app(ShipTransfer::class)(StockTransfer::query()->find($t->id), $ship);
    config(['inventory.transfers.two_step' => true]);

    $none = new PostingOptions(idempotencyKey: 'recv-none');
    app(ReceiveTransfer::class)($t, [], $none);
    $again = app(ReceiveTransfer::class)(StockTransfer::query()->find($t->id), [], $none);

    expect($again->status)->toBe(TransferStatus::Discrepancy)
        ->and(Stock::onHand($this->a, $this->transit))->toBe('4.000000');
});

it('refuses to reverse a transfer whose stock was already used, and changes nothing', function () {
    $t = transfer($this);
    app(ShipTransfer::class)($t);
    app(ReceiveTransfer::class)($t);
    Stock::issue($this->a, $this->wh2, 4);

    expect(fn () => app(ReverseTransfer::class)($t))->toThrow(InsufficientStock::class);
    expect($t->fresh()->status)->toBe(TransferStatus::Received)
        ->and(StockMovementBatch::query()->whereNotNull('reverses_batch_id')->count())->toBe(0)
        ->and(Stock::onHand($this->b, $this->wh2))->toBe('2.000000');
});
