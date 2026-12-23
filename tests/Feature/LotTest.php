<?php

use Eloysium\Inventory\Actions\Catalog\ChangeTrackingType;
use Eloysium\Inventory\Actions\Catalog\CreateLot;
use Eloysium\Inventory\Actions\Catalog\UpdateLot;
use Eloysium\Inventory\Actions\Catalog\UpdateProduct;
use Eloysium\Inventory\Actions\Documents\CreateAdjustment;
use Eloysium\Inventory\Actions\Documents\CreateTransfer;
use Eloysium\Inventory\Actions\Documents\PostAdjustment;
use Eloysium\Inventory\Actions\Documents\ReceiveTransfer;
use Eloysium\Inventory\Actions\Documents\ResolveTransferDiscrepancy;
use Eloysium\Inventory\Actions\Documents\ReverseTransfer;
use Eloysium\Inventory\Actions\Documents\ShipTransfer;
use Eloysium\Inventory\Actions\Stock\AdjustStock;
use Eloysium\Inventory\Actions\Stock\ReverseMovementBatch;
use Eloysium\Inventory\Actions\Stock\ScrapStock;
use Eloysium\Inventory\Data\AdjustmentData;
use Eloysium\Inventory\Data\AdjustmentLineData;
use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Data\StockMoveData;
use Eloysium\Inventory\Data\TransferData;
use Eloysium\Inventory\Data\TransferLineData;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Enums\TransferResolution;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Exceptions\InsufficientStock;
use Eloysium\Inventory\Exceptions\InvalidLot;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\LotExpired;
use Eloysium\Inventory\Exceptions\TrackingTypeLocked;
use Eloysium\Inventory\Ledger\LevelRebuilder;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Reports\InTransitReport;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Tests\Fixtures\Stock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->milk = Stock::batchVariant(['name' => 'Milk']);
    $this->wh = Stock::location('WH1');
    $this->shop = Stock::location('SHOP');
});

afterEach(fn () => Carbon::setTestNow());

it('creates lots with normalized codes that are unique per variant', function () {
    $lot = app(CreateLot::class)($this->milk, new LotData(' l-1 ', '2026-01-01', '2026-06-30'));
    $other = Stock::batchVariant(['name' => 'Yoghurt']);
    app(CreateLot::class)($other, new LotData('L-1'));

    expect($lot->fresh()->code)->toBe('L-1')
        ->and($lot->fresh()->expires_at->toDateString())->toBe('2026-06-30')
        ->and(fn () => app(CreateLot::class)($this->milk, new LotData('L-1')))->toThrow(InvalidLot::class, 'already has')
        ->and(fn () => app(CreateLot::class)($this->milk, new LotData('  ')))->toThrow(InvalidLot::class)
        ->and(fn () => app(CreateLot::class)($this->milk, new LotData('X', expiresAt: 'soonish')))->toThrow(InvalidLot::class, 'valid date')
        ->and(fn () => app(CreateLot::class)($this->milk, new LotData('X', '2026-02-01', '2026-01-01')))->toThrow(InvalidLot::class, 'before')
        ->and(fn () => app(CreateLot::class)(Stock::variant(['name' => 'Pen']), new LotData('X')))->toThrow(InvalidLot::class, 'not batch-tracked');

    config(['inventory.features.lots' => false]);
    expect(fn () => app(CreateLot::class)($this->milk, new LotData('X')))->toThrow(InvalidProduct::class);
});

it('updates lots and asks for a new expiry warning when the date changes', function () {
    $lot = app(CreateLot::class)($this->milk, new LotData('A', expiresAt: '2026-06-30'));
    app(CreateLot::class)($this->milk, new LotData('B'));
    $lot->forceFill(['expiry_notified_at' => now()])->save();

    app(UpdateLot::class)($lot, ['code' => 'a2']);
    expect($lot->fresh()->code)->toBe('A2')->and($lot->fresh()->expiry_notified_at)->not->toBeNull();

    app(UpdateLot::class)($lot, ['expires_at' => '2026-07-31']);
    expect($lot->fresh()->expires_at->toDateString())->toBe('2026-07-31')->and($lot->fresh()->expiry_notified_at)->toBeNull();

    expect(fn () => app(UpdateLot::class)($lot->fresh(), ['code' => 'B']))->toThrow(InvalidLot::class, 'already has')
        ->and(fn () => app(UpdateLot::class)($lot->fresh(), ['manufactured_at' => '2027-01-01']))->toThrow(InvalidLot::class, 'before');
});

it('keeps a separate balance per lot', function () {
    Stock::receive($this->milk, $this->wh, 10, '2', lot: new LotData('A', expiresAt: '2099-01-01'));
    Stock::receive($this->milk, $this->wh, 5, '2', lot: 'b');
    $posted = Stock::issue($this->milk, $this->wh, 4, lot: 'A');

    $lot = Lot::query()->where('code', 'A')->sole();
    $level = StockLevel::query()->where('lot_id', $lot->id)->sole();

    expect($posted->movements->first()->lot_id)->toBe($lot->id)
        ->and($level->lot_key)->toBe($lot->id)
        ->and(Stock::onHand($this->milk, $this->wh, lot: 'A'))->toBe('6.000000')
        ->and(Stock::onHand($this->milk, $this->wh, lot: 'B'))->toBe('5.000000')
        ->and(Stock::onHand($this->milk, $this->wh))->toBe('11.000000')
        // Lot B has 5 and the shelf 11, but lot A only 6.
        ->and(fn () => Stock::issue($this->milk, $this->wh, 7, lot: 'A'))->toThrow(InsufficientStock::class);
});

it('requires the right lot', function () {
    Stock::receive($this->milk, $this->wh, 5, '2', lot: 'A');
    $other = Stock::batchVariant(['name' => 'Yoghurt']);
    $foreign = app(CreateLot::class)($other, new LotData('Y'));
    $pen = Stock::variant(['name' => 'Pen']);

    expect(fn () => Stock::receive($this->milk, $this->wh, 1))->toThrow(InvalidMovement::class, 'needs a lot')
        ->and(fn () => Stock::issue($this->milk, $this->wh, 1, lot: 'NOPE'))->toThrow(InvalidLot::class, 'no lot')
        ->and(fn () => Stock::issue($this->milk, $this->wh, 1, lot: $foreign))->toThrow(InvalidLot::class, 'does not belong')
        ->and(fn () => Stock::issue($this->milk, $this->wh, 1, lot: $foreign->id))->toThrow(InvalidLot::class, 'no lot')
        ->and(fn () => Stock::receive($pen, $this->wh, 1, lot: 'A'))->toThrow(InvalidLot::class, 'not batch-tracked')
        ->and(Lot::query()->where('variant_id', $this->milk->id)->pluck('code')->all())->toBe(['A']);

    // The ledger checks too, for callers that build batches themselves.
    $post = fn (?Lot $lot) => app(StockLedger::class)->post(new MovementBatch(MovementType::Receipt, [
        new PlannedMovement($this->milk, Location::system(LocationUsage::Supplier), $this->wh, Quantity::of(1), lot: $lot),
    ]));
    expect(fn () => $post(null))->toThrow(InvalidMovement::class)->and(fn () => $post($foreign))->toThrow(InvalidLot::class);
});

it('refuses a receipt whose dates contradict the existing lot', function () {
    Stock::receive($this->milk, $this->wh, 5, '2', lot: new LotData('A', expiresAt: '2099-01-01'));
    Stock::receive($this->milk, $this->wh, 5, '2', lot: new LotData('A', expiresAt: '2099-01-01'));

    expect(fn () => Stock::receive($this->milk, $this->wh, 5, '2', lot: new LotData('A', expiresAt: '2098-01-01')))->toThrow(InvalidLot::class, 'different expiry')
        ->and(Stock::onHand($this->milk, $this->wh))->toBe('10.000000');
});

it('creates no lot when the receipt fails, and replays a retried one', function () {
    expect(fn () => Stock::receive($this->milk, $this->wh, '0.5', '2', lot: 'A'))->toThrow(Exception::class)
        ->and(Lot::query()->count())->toBe(0);

    $options = new PostingOptions(idempotencyKey: 'grn-1');
    $first = Stock::receive($this->milk, $this->wh, 5, '2', $options, 'A');
    $again = Stock::receive($this->milk, $this->wh, 5, '2', $options, 'A');

    expect($first->replayed)->toBeFalse()->and($again->replayed)->toBeTrue()
        ->and(fn () => Stock::receive($this->milk, $this->wh, 5, '2', $options, 'B'))->toThrow(IdempotencyKeyConflict::class)
        ->and(Lot::query()->pluck('code')->all())->toBe(['A']);
});

it('blocks only the issue of expired lots, from the day after expiry', function () {
    Stock::receive($this->milk, $this->wh, 10, '2', lot: new LotData('A', expiresAt: '2026-12-31'));

    Carbon::setTestNow('2026-12-31 23:30:00');
    $issued = Stock::issue($this->milk, $this->wh, 1, lot: 'A');

    Carbon::setTestNow('2027-01-01 00:30:00');
    expect(fn () => Stock::issue($this->milk, $this->wh, 1, lot: 'A'))->toThrow(LotExpired::class, '2026-12-31');

    // Everything that clears or corrects expired stock still works.
    Stock::transfer($this->milk, $this->wh, $this->shop, 2, lot: 'A');
    app(ScrapStock::class)(new StockMoveData($this->milk, $this->wh, 3, lot: 'A'));
    app(AdjustStock::class)($this->milk, $this->wh, -1, 'expired', lot: 'A');
    app(ReverseMovementBatch::class)($issued->batch);
    expect(Stock::onHand($this->milk, $this->wh, lot: 'A'))->toBe('4.000000');

    config(['inventory.lots.allow_expired_issue' => true]);
    Stock::issue($this->milk, $this->wh, 4, lot: 'A');
    expect(Stock::onHand($this->milk, $this->wh))->toBe('0.000000');
});

it('uses the business date and the current expiry date', function () {
    config(['inventory.stock.allow_backdating' => true]);
    Stock::receive($this->milk, $this->wh, 10, '2', lot: new LotData('A', expiresAt: '2026-12-31'));
    Carbon::setTestNow('2027-01-05 12:00:00');
    $stale = Lot::query()->sole();

    // Left the shelf on the last good day, recorded later.
    Stock::issue($this->milk, $this->wh, 1, new PostingOptions(occurredAt: Carbon::parse('2026-12-31 10:00:00')), 'A');

    app(UpdateLot::class)(Lot::query()->sole(), ['expires_at' => '2027-02-01']);
    Stock::issue($this->milk, $this->wh, 1, lot: $stale); // extended since this model was loaded

    expect(Stock::onHand($this->milk, $this->wh))->toBe('8.000000');
});

it('carries lots through adjustments and their reversal', function () {
    Stock::receive($this->milk, $this->wh, 5, '2', lot: 'A');
    Stock::receive($this->milk, $this->wh, 5, '2', lot: 'B');

    $adjustment = app(CreateAdjustment::class)(new AdjustmentData($this->wh, [
        new AdjustmentLineData($this->milk, -2, lot: 'A'),
        new AdjustmentLineData($this->milk, 3, lot: 'B'),
    ]));
    app(PostAdjustment::class)($adjustment);
    expect(Stock::onHand($this->milk, $this->wh, lot: 'A'))->toBe('3.000000')
        ->and(Stock::onHand($this->milk, $this->wh, lot: 'B'))->toBe('8.000000');

    app(ReverseMovementBatch::class)($adjustment->batch);
    expect(Stock::onHand($this->milk, $this->wh, lot: 'A'))->toBe('5.000000')
        ->and(Stock::onHand($this->milk, $this->wh, lot: 'B'))->toBe('5.000000')
        ->and(fn () => app(CreateAdjustment::class)(new AdjustmentData($this->wh, [new AdjustmentLineData($this->milk, 1)])))->toThrow(InvalidMovement::class);
});

it('treats a retried quick adjustment for another lot as a conflict', function () {
    Stock::receive($this->milk, $this->wh, 5, '2', lot: 'A');
    Stock::receive($this->milk, $this->wh, 5, '2', lot: 'B');
    $options = new PostingOptions(idempotencyKey: 'adj-1');
    $adjust = fn (string $lot) => app(AdjustStock::class)($this->milk, $this->wh, -1, options: $options, lot: $lot);

    $first = $adjust('A');

    expect($adjust('A')->is($first))->toBeTrue()
        ->and(fn () => $adjust('B'))->toThrow(IdempotencyKeyConflict::class)
        ->and(Stock::onHand($this->milk, $this->wh))->toBe('9.000000');
});

it('keeps lots apart through transit, a short receipt and a full reversal', function () {
    Stock::receive($this->milk, $this->wh, 5, '2', lot: 'A');
    Stock::receive($this->milk, $this->wh, 5, '4', lot: 'B');
    $transit = Location::system(LocationUsage::Transit);

    $transfer = app(CreateTransfer::class)(new TransferData($this->wh, $this->shop, [
        new TransferLineData($this->milk, 4, 'A'),
        new TransferLineData($this->milk, 5, 'B'),
    ]));
    app(ShipTransfer::class)($transfer);
    expect(Stock::onHand($this->milk, $transit, lot: 'A'))->toBe('4.000000')
        ->and(Stock::onHand($this->milk, $transit, lot: 'B'))->toBe('5.000000')
        ->and(InTransitReport::make()->rows()->pluck('lot')->all())->toBe(['A', 'B']);

    $lines = $transfer->lines()->orderBy('id')->pluck('id');
    app(ReceiveTransfer::class)($transfer, [$lines[0] => 4, $lines[1] => 3]);
    app(ResolveTransferDiscrepancy::class)($transfer, TransferResolution::Loss);
    expect(Stock::onHand($this->milk, $this->shop, lot: 'A'))->toBe('4.000000')
        ->and(Stock::onHand($this->milk, $this->shop, lot: 'B'))->toBe('3.000000')
        ->and(Stock::onHand($this->milk, $transit))->toBe('0.000000');

    app(ReverseTransfer::class)($transfer);
    expect(Stock::onHand($this->milk, $this->wh, lot: 'A'))->toBe('5.000000')
        ->and(Stock::onHand($this->milk, $this->wh, lot: 'B'))->toBe('5.000000')
        ->and(app(LevelRebuilder::class)->drift())->toBe([]);
});

it('averages cost over all lots globally, and per lot with location scope', function (string $scope, string $expected) {
    config(['inventory.costing.scope' => $scope]);
    Stock::receive($this->milk, $this->wh, 10, '2', lot: 'A');
    Stock::receive($this->milk, $this->wh, 10, '4', lot: 'B');

    expect(Stock::issue($this->milk, $this->wh, 5, lot: 'B')->movements->first()->total_cost)->toBe($expected);
})->with([['global', '15.000000'], ['location', '20.000000']]);

it('finds and repairs drift per lot', function () {
    Stock::receive($this->milk, $this->wh, 5, '2', lot: 'A');
    Stock::receive($this->milk, $this->wh, 5, '2', lot: 'B');
    $rebuilder = app(LevelRebuilder::class);

    // The total stays right; only the split between the lots is wrong.
    DB::table('inv_stock_levels')->where('lot_id', Lot::query()->where('code', 'A')->value('id'))->update(['on_hand' => '7']);
    DB::table('inv_stock_levels')->where('lot_id', Lot::query()->where('code', 'B')->value('id'))->update(['on_hand' => '3']);

    expect($rebuilder->drift())->toHaveCount(2)
        ->and($rebuilder->rebuild())->toBe(2)
        ->and($rebuilder->drift())->toBe([])
        ->and(Stock::onHand($this->milk, $this->wh, lot: 'A'))->toBe('5.000000');

    // A missing row comes back with its lot.
    StockLevel::query()->delete();
    $rebuilder->rebuild();
    expect(StockLevel::query()->whereNotNull('lot_id')->whereColumn('lot_id', 'lot_key')->count())->toBe(2);
});

it('locks the tracking type once a lot exists', function () {
    app(CreateLot::class)($this->milk, new LotData('A'));

    expect(fn () => app(ChangeTrackingType::class)($this->milk->product, TrackingType::Quantity))->toThrow(TrackingTypeLocked::class)
        ->and(StockMovement::query()->count())->toBe(0);
});

it('accepts only real dates, in the app time zone', function (string $given, ?string $stored) {
    config(['app.timezone' => 'Asia/Manila']);
    $create = fn () => app(CreateLot::class)($this->milk, new LotData('A', expiresAt: $given))->fresh();

    if ($stored === null) {
        expect($create)->toThrow(InvalidLot::class, 'valid date');

        return;
    }

    $lot = $create();
    expect($lot->expires_at->toDateString())->toBe($stored)->and($lot->toArray()['expires_at'])->toBe($stored);
})->with([
    ['2026-12-31', '2026-12-31'],
    ['2026-12-30T16:00:00.000000Z', '2026-12-31'], // midnight on the 31st in Manila
    ['2026-02-31', null],
    ['2026-02-31T00:00:00Z', null],
    ['2026-12-31T99:00:00Z', null],
    ['2026', null],
    ['+1 day', null],
    ['05/06/2027', null],
]);

it('expires at midnight in the app time zone', function () {
    $zone = date_default_timezone_get();
    config(['app.timezone' => 'Asia/Manila']);
    date_default_timezone_set('Asia/Manila');

    try {
        Stock::receive($this->milk, $this->wh, 5, '2', lot: new LotData('A', expiresAt: '2026-12-31'));
        Carbon::setTestNow(Carbon::parse('2026-12-31T15:30:00Z')); // 23:30 in Manila
        Stock::issue($this->milk, $this->wh, 1, lot: 'A');
        Carbon::setTestNow(Carbon::parse('2026-12-31T16:30:00Z')); // 00:30 the next day
        expect(fn () => Stock::issue($this->milk, $this->wh, 1, lot: 'A'))->toThrow(LotExpired::class);
    } finally {
        date_default_timezone_set($zone);
    }
});

it('refuses to post with a product loaded before its tracking type or active flag changed', function () {
    $pen = Stock::variant(['name' => 'Pen']);
    $stale = $pen->fresh(['product']);
    app(ChangeTrackingType::class)($pen->product, TrackingType::Batch);

    expect(fn () => Stock::receive($stale, $this->wh, 1, '1'))->toThrow(InvalidMovement::class, 'changed in the meantime');

    $staleMilk = $this->milk->fresh(['product']);
    app(ChangeTrackingType::class)($this->milk->product, TrackingType::Quantity);
    expect(fn () => app(CreateLot::class)($staleMilk, new LotData('A')))->toThrow(InvalidLot::class, 'not batch-tracked')
        ->and(fn () => Stock::receive($staleMilk, $this->wh, 1, '1', lot: 'A'))->toThrow(InvalidLot::class)
        ->and(Lot::query()->count())->toBe(0);

    $cup = Stock::variant(['name' => 'Cup']);
    $staleCup = $cup->fresh(['product']);
    app(UpdateProduct::class)($cup->product, ['is_active' => false]);
    expect(fn () => Stock::receive($staleCup, $this->wh, 1, '1'))->toThrow(InvalidMovement::class, 'active');
});

it('replays retries after the lot was edited', function () {
    $receipt = new PostingOptions(idempotencyKey: 'grn');
    $data = new LotData('A', expiresAt: '2099-01-01');
    Stock::receive($this->milk, $this->wh, 5, '2', $receipt, $data);
    $lot = Lot::query()->sole();
    $adjust = fn (Lot|string $lot) => app(AdjustStock::class)($this->milk, $this->wh, -1, options: new PostingOptions(idempotencyKey: 'adj'), lot: $lot);
    $adjust('A');

    app(UpdateLot::class)($lot, ['expires_at' => '2098-01-01']);
    expect(Stock::receive($this->milk, $this->wh, 5, '2', $receipt, $data)->replayed)->toBeTrue();

    // After a rename the old code means nothing, but the lot itself still matches.
    app(UpdateLot::class)($lot, ['code' => 'A-NEW']);
    expect(Stock::receive($this->milk, $this->wh, 5, '2', $receipt, $lot)->replayed)->toBeTrue()
        ->and(fn () => Stock::receive($this->milk, $this->wh, 5, '2', $receipt, 'A'))->toThrow(IdempotencyKeyConflict::class)
        ->and(fn () => $adjust('A'))->toThrow(IdempotencyKeyConflict::class);
    $adjust($lot);
    expect(Stock::onHand($this->milk, $this->wh))->toBe('4.000000')->and(Lot::query()->count())->toBe(1);
});

it('updates the stored lot, not the loaded copy', function () {
    $lot = app(CreateLot::class)($this->milk, new LotData('A', '2026-01-01', '2026-06-30'));
    $stale = $lot->fresh();
    app(UpdateLot::class)($lot, ['expires_at' => '2026-07-31']);

    app(UpdateLot::class)($stale, ['expires_at' => '2026-06-30']);
    expect($lot->fresh()->expires_at->toDateString())->toBe('2026-06-30');

    app(UpdateLot::class)($lot, ['expires_at' => '2026-02-01']);
    expect(fn () => app(UpdateLot::class)($stale, ['manufactured_at' => '2026-03-01']))->toThrow(InvalidLot::class, 'before');
});

it('never takes an accented code for the plain one', function () {
    Stock::receive($this->milk, $this->wh, 5, '2', lot: 'E1');

    try {
        Stock::receive($this->milk, $this->wh, 3, '2', lot: 'É1');
    } catch (InvalidLot) {
        // MySQL's collation makes the codes clash: refused, not merged.
    }

    expect(Stock::onHand($this->milk, $this->wh, lot: 'E1'))->toBe('5.000000');
});
