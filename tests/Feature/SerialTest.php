<?php

use Eloysium\Inventory\Actions\Catalog\ChangeTrackingType;
use Eloysium\Inventory\Actions\Catalog\CreateLot;
use Eloysium\Inventory\Actions\Catalog\RegisterStockUnits;
use Eloysium\Inventory\Actions\Catalog\UpdateStockUnit;
use Eloysium\Inventory\Actions\Documents\CreateAdjustment;
use Eloysium\Inventory\Actions\Documents\CreateStockCount;
use Eloysium\Inventory\Actions\Documents\CreateTransfer;
use Eloysium\Inventory\Actions\Documents\PostAdjustment;
use Eloysium\Inventory\Actions\Documents\ReceiveTransfer;
use Eloysium\Inventory\Actions\Documents\RecordCount;
use Eloysium\Inventory\Actions\Documents\ResolveTransferDiscrepancy;
use Eloysium\Inventory\Actions\Documents\ReverseTransfer;
use Eloysium\Inventory\Actions\Documents\ShipTransfer;
use Eloysium\Inventory\Actions\Documents\StartStockCount;
use Eloysium\Inventory\Actions\Stock\AdjustStock;
use Eloysium\Inventory\Actions\Stock\ImportOpeningStock;
use Eloysium\Inventory\Actions\Stock\ReceiveStock;
use Eloysium\Inventory\Actions\Stock\ReverseMovementBatch;
use Eloysium\Inventory\Actions\Stock\ScrapStock;
use Eloysium\Inventory\Data\AdjustmentData;
use Eloysium\Inventory\Data\AdjustmentLineData;
use Eloysium\Inventory\Data\CountEntryData;
use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Data\OpeningStockRow;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Data\StockCountData;
use Eloysium\Inventory\Data\StockMoveData;
use Eloysium\Inventory\Data\StockUnitData;
use Eloysium\Inventory\Data\TransferData;
use Eloysium\Inventory\Data\TransferLineData;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\StockUnitStatus;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Enums\TransferResolution;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Exceptions\InvalidLot;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Exceptions\OpeningStockImportFailed;
use Eloysium\Inventory\Exceptions\SerialNotAtLocation;
use Eloysium\Inventory\Exceptions\TrackingTypeLocked;
use Eloysium\Inventory\Exceptions\UnknownAttribute;
use Eloysium\Inventory\Ledger\LevelRebuilder;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Ledger\UnitRebuilder;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Reports\InTransitReport;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Tests\Fixtures\Stock;

beforeEach(function () {
    $this->phone = Stock::serialVariant(['name' => 'Phone']);
    $this->wh = Stock::location('WH1');
    $this->shop = Stock::location('SHOP');
    $this->unit = fn (string $serial) => Stock::unit($this->phone, $serial);
    $this->state = function (string $serial): array {
        $unit = Stock::unit($this->phone, $serial);

        return [$unit->status->value, $unit->location?->full_code, $unit->unit_cost];
    };
});

it('registers units without stock, all or none', function () {
    $units = app(RegisterStockUnits::class)($this->phone, [' sn-1 ', new StockUnitData('SN-2')]);

    expect(array_map(fn (StockUnit $u) => $u->serial_number, $units))->toBe(['SN-1', 'SN-2'])
        ->and(($this->state)('SN-1'))->toBe(['registered', null, null])
        ->and(Stock::onHand($this->phone))->toBe('0.000000')
        ->and(fn () => app(RegisterStockUnits::class)($this->phone, ['SN-3', 'SN-1']))->toThrow(InvalidStockUnit::class, 'already has')
        ->and(fn () => app(RegisterStockUnits::class)($this->phone, ['SN-3', 'sn-3']))->toThrow(InvalidStockUnit::class, 'more than once')
        ->and(fn () => app(RegisterStockUnits::class)($this->phone, [' ']))->toThrow(InvalidStockUnit::class, 'characters')
        ->and(fn () => app(RegisterStockUnits::class)(Stock::variant(['name' => 'Pen']), ['X']))->toThrow(InvalidStockUnit::class, 'not serial-tracked')
        ->and(StockUnit::query()->count())->toBe(2);

    // Unique per variant only.
    app(RegisterStockUnits::class)(Stock::serialVariant(['name' => 'Tablet']), ['SN-1']);

    config(['inventory.features.serials' => false]);
    expect(fn () => app(RegisterStockUnits::class)($this->phone, ['X']))->toThrow(InvalidProduct::class);
});

it('corrects a unit without touching what the ledger keeps', function () {
    config(['inventory.features.lots' => true]);
    Stock::receiveUnits($this->phone, $this->wh, ['A', 'B'], '10');
    $stale = ($this->unit)('A');
    $lot = app(CreateLot::class)($this->phone, new LotData('L1'));
    $foreign = app(CreateLot::class)(Stock::batchVariant(['name' => 'Milk']), new LotData('M1'));
    Stock::transferUnits($this->phone, $this->wh, $this->shop, ['A']);

    app(UpdateStockUnit::class)($stale, ['serial_number' => 'a-2', 'lot_id' => $lot->id]);
    expect(($this->state)('A-2'))->toBe(['in_stock', 'SHOP', '10.000000'])
        ->and($stale->lot->code)->toBe('L1')
        ->and(fn () => app(UpdateStockUnit::class)($stale, ['serial_number' => 'B']))->toThrow(InvalidStockUnit::class, 'already has')
        ->and(fn () => app(UpdateStockUnit::class)($stale, ['lot_id' => $foreign->id]))->toThrow(InvalidLot::class)
        ->and(fn () => app(UpdateStockUnit::class)($stale, ['lot_id' => 'L1']))->toThrow(InvalidLot::class)
        ->and(fn () => app(UpdateStockUnit::class)($stale, ['location_id' => 1]))->toThrow(UnknownAttribute::class);

    app(UpdateStockUnit::class)($stale, ['lot_id' => null]);
    expect($stale->fresh()->lot_id)->toBeNull();
});

it('moves one unit per movement and tracks where each one is', function () {
    $posted = Stock::receiveUnits($this->phone, $this->wh, ['A', 'B', 'C', 'D'], '10');
    expect($posted->movements)->toHaveCount(4)
        ->and($posted->movements->every(fn (StockMovement $m) => $m->quantity === '1.000000' && $m->stock_unit_id !== null && $m->lot_id === null))->toBeTrue()
        ->and(Stock::onHand($this->phone, $this->wh))->toBe('4.000000')
        ->and(($this->state)('A'))->toBe(['in_stock', 'WH1', '10.000000']);

    Stock::transferUnits($this->phone, $this->wh, $this->shop, ['A']);
    Stock::issueUnits($this->phone, $this->wh, [($this->unit)('B'), ($this->unit)('C')->id]);
    app(ScrapStock::class)(new StockMoveData($this->phone, $this->wh, 1, units: ['d']));

    expect(($this->state)('A'))->toBe(['in_stock', 'SHOP', '10.000000'])
        ->and(($this->state)('B')[0])->toBe('issued')
        ->and(($this->state)('C')[0])->toBe('issued')
        ->and(($this->state)('D')[0])->toBe('scrapped')
        ->and(Stock::onHand($this->phone))->toBe('1.000000');
});

it('requires the right units', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A', 'B'], '10');
    $tablet = Stock::serialVariant(['name' => 'Tablet']);
    [$foreign] = app(RegisterStockUnits::class)($tablet, ['T']);
    $pen = Stock::variant(['name' => 'Pen']);
    $receive = fn (string|int $quantity, ?array $units) => app(ReceiveStock::class)(new StockMoveData($this->phone, $this->wh, $quantity, units: $units));

    expect(fn () => $receive(1, null))->toThrow(InvalidMovement::class, 'needs a serial unit')
        ->and(fn () => $receive(1, []))->toThrow(InvalidMovement::class, 'needs a serial unit')
        ->and(fn () => $receive(3, ['X', 'Y']))->toThrow(InvalidStockUnit::class, 'does not match')
        ->and(fn () => Stock::receiveUnits($this->phone, $this->wh, ['X', 'x']))->toThrow(InvalidStockUnit::class, 'more than once')
        ->and(fn () => Stock::issueUnits($this->phone, $this->wh, ['A', ($this->unit)('A')->id]))->toThrow(InvalidStockUnit::class, 'more than once')
        ->and(fn () => Stock::issueUnits($this->phone, $this->wh, ['NOPE']))->toThrow(InvalidStockUnit::class, 'no serial')
        ->and(fn () => Stock::issueUnits($this->phone, $this->wh, [$foreign]))->toThrow(InvalidStockUnit::class, 'does not belong')
        ->and(fn () => Stock::issueUnits($this->phone, $this->wh, [$foreign->id]))->toThrow(InvalidStockUnit::class, 'no serial')
        ->and(fn () => Stock::receiveUnits($pen, $this->wh, ['X']))->toThrow(InvalidStockUnit::class, 'not serial-tracked')
        ->and(fn () => app(ReceiveStock::class)(new StockMoveData($this->phone, $this->wh, 1, lot: 'L', units: ['X'])))->toThrow(InvalidLot::class)
        // Nothing half-registered by the refused receipts.
        ->and(StockUnit::query()->where('variant_id', $this->phone->id)->count())->toBe(2);

    // The ledger checks too, for callers that build batches themselves.
    $post = fn (?StockUnit $unit, int $quantity) => app(StockLedger::class)->post(new MovementBatch(MovementType::Issue, [
        new PlannedMovement($this->phone, $this->wh, Location::system(LocationUsage::Customer), Quantity::of($quantity), unit: $unit),
    ]));
    expect(fn () => $post(null, 1))->toThrow(InvalidMovement::class)
        ->and(fn () => $post($foreign, 1))->toThrow(InvalidStockUnit::class, 'does not belong')
        ->and(fn () => $post(($this->unit)('A'), 2))->toThrow(InvalidStockUnit::class, 'one serial unit');
});

it('only moves a unit from where it is', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A', 'B'], '10');
    Stock::transferUnits($this->phone, $this->wh, $this->shop, ['B']);
    app(RegisterStockUnits::class)($this->phone, ['NEW']);

    // The warehouse has one in stock, but it isn't this one.
    expect(fn () => Stock::issueUnits($this->phone, $this->wh, ['B']))->toThrow(SerialNotAtLocation::class, 'at [SHOP], not at [WH1]')
        ->and(fn () => Stock::issueUnits($this->phone, $this->wh, ['NEW']))->toThrow(SerialNotAtLocation::class, 'not in stock')
        ->and(fn () => Stock::receiveUnits($this->phone, $this->shop, ['A']))->toThrow(SerialNotAtLocation::class, 'already in stock')
        ->and(fn () => app(AdjustStock::class)($this->phone, $this->shop, 1, unit: 'A'))->toThrow(SerialNotAtLocation::class, 'already in stock');

    // Allowing negative stock doesn't let a unit be in two places.
    config(['inventory.stock.allow_negative' => true]);
    expect(fn () => Stock::issueUnits($this->phone, $this->wh, ['B']))->toThrow(SerialNotAtLocation::class)
        ->and(StockMovement::query()->count())->toBe(3);
});

it('checks a unit moved twice in one batch against its new place, and reverses that', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A'], '10');
    $unit = ($this->unit)('A');
    $customer = Location::system(LocationUsage::Customer);
    $line = fn (Location $from, Location $to) => new PlannedMovement($this->phone, $from, $to, Quantity::of(1), unit: $unit);
    $post = fn (array $lines) => app(StockLedger::class)->post(new MovementBatch(MovementType::Issue, $lines));

    expect(fn () => $post([$line($this->shop, $customer), $line($this->wh, $this->shop)]))->toThrow(SerialNotAtLocation::class);

    $posted = $post([$line($this->wh, $this->shop), $line($this->shop, $customer)]);
    expect(($this->state)('A')[0])->toBe('issued');

    app(ReverseMovementBatch::class)($posted->batch);
    expect(($this->state)('A'))->toBe(['in_stock', 'WH1', '10.000000'])
        ->and(app(LevelRebuilder::class)->drift())->toBe([])
        ->and(app(UnitRebuilder::class)->drift())->toBe([]);
});

it('uses each unit\'s own cost under every method', function (string $method, string $scope) {
    $this->phone->update(['standard_cost' => '7']);
    config(['inventory.costing.method' => $method, 'inventory.costing.scope' => $scope]);
    Stock::receiveUnits($this->phone, $this->wh, ['CHEAP'], '10');
    Stock::receiveUnits($this->phone, $this->wh, ['DEAR'], '30');
    Stock::transferUnits($this->phone, $this->wh, $this->shop, ['DEAR']);

    $issued = Stock::issueUnits($this->phone, $this->shop, ['DEAR']);
    expect($issued->movements->first()->total_cost)->toBe('30.000000');

    if ($method === 'weighted_average') {
        // The average of what is left is the cheap unit's cost.
        expect($this->phone->fresh()->average_cost)->toBe('10.000000');
    }

    // Without a cost: a new unit takes the method's, a returning one keeps its own.
    Stock::receiveUnits($this->phone, $this->wh, ['UNCOSTED', 'DEAR']);
    expect(($this->state)('UNCOSTED')[2])->toBe($method === 'standard' ? '7.000000' : '10.000000')
        ->and(($this->state)('DEAR'))->toBe(['in_stock', 'WH1', '30.000000']);

    Stock::issueUnits($this->phone, $this->wh, ['DEAR']);
    Stock::receiveUnits($this->phone, $this->wh, ['DEAR'], '25');
    expect(($this->state)('DEAR')[2])->toBe('25.000000');
})->with([['weighted_average', 'global'], ['weighted_average', 'location'], ['standard', 'global']]);

it('reverses a receipt only while its units are still there', function () {
    $receipt = Stock::receiveUnits($this->phone, $this->wh, ['A', 'B'], '10');
    $issue = Stock::issueUnits($this->phone, $this->wh, ['A']);

    expect(fn () => app(ReverseMovementBatch::class)($receipt->batch))->toThrow(SerialNotAtLocation::class);

    app(ReverseMovementBatch::class)($issue->batch);
    expect(($this->state)('A'))->toBe(['in_stock', 'WH1', '10.000000']);

    app(ReverseMovementBatch::class)($receipt->batch);
    expect(($this->state)('A'))->toBe(['registered', null, null])
        ->and(Stock::onHand($this->phone))->toBe('0.000000');

    Stock::receiveUnits($this->phone, $this->shop, ['A'], '12');
    expect(($this->state)('A'))->toBe(['in_stock', 'SHOP', '12.000000'])
        ->and(app(UnitRebuilder::class)->drift())->toBe([]);
});

it('does not bring a unit back through a reversal when it has moved on since', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A'], '10');
    $lost = app(AdjustStock::class)($this->phone, $this->wh, -1, 'lost', unit: 'A');
    expect(($this->state)('A')[0])->toBe('written_off');

    app(AdjustStock::class)($this->phone, $this->wh, 1, 'found', unit: 'A');
    Stock::issueUnits($this->phone, $this->wh, ['A']);

    // Undoing the old write-off now would restock a unit the customer has.
    expect(fn () => app(ReverseMovementBatch::class)($lost->batch))->toThrow(SerialNotAtLocation::class)
        ->and(($this->state)('A')[0])->toBe('issued')
        ->and(Stock::onHand($this->phone))->toBe('0.000000');
});

it('undoes only the last of two sales of a unit', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A'], '10');
    $sale1 = Stock::issueUnits($this->phone, $this->wh, ['A']);
    $return = Stock::receiveUnits($this->phone, $this->wh, ['A'], '20');
    $sale2 = Stock::issueUnits($this->phone, $this->wh, ['A']);
    $reverse = fn ($posted) => app(ReverseMovementBatch::class)($posted->batch);

    expect(fn () => $reverse($sale1))->toThrow(InvalidStockUnit::class, 'moved again since')
        ->and(($this->state)('A')[0])->toBe('issued');

    // Newest first, each one works.
    $reverse($sale2);
    expect(($this->state)('A'))->toBe(['in_stock', 'WH1', '20.000000']);
    $reverse($return);
    $reverse($sale1);
    expect(($this->state)('A'))->toBe(['in_stock', 'WH1', '10.000000'])
        ->and(app(UnitRebuilder::class)->drift())->toBe([]);
});

it('keeps every movement of a returned unit reversible, newest first', function () {
    $receipt = Stock::receiveUnits($this->phone, $this->wh, ['A'], '10');
    $sale = Stock::issueUnits($this->phone, $this->wh, ['A']);
    $return = Stock::receiveUnits($this->phone, $this->wh, ['A']); // same place, same cost as the first receipt
    $reverse = fn ($posted) => app(ReverseMovementBatch::class)($posted->batch);

    // Taking the first receipt back here would leave the sale irreversible.
    expect(fn () => $reverse($receipt))->toThrow(InvalidStockUnit::class, 'moved again since');

    $reverse($return);
    $reverse($sale);
    $reverse($receipt);
    expect(($this->state)('A'))->toBe(['registered', null, null])
        ->and(Stock::onHand($this->phone))->toBe('0.000000');
});

it('does not undo an old write-off after a mistaken return of a sold unit', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A'], '10');
    $lost = app(AdjustStock::class)($this->phone, $this->wh, -1, 'lost', unit: 'A');
    app(AdjustStock::class)($this->phone, $this->wh, 1, 'found', unit: 'A');
    $sale = Stock::issueUnits($this->phone, $this->wh, ['A']);
    app(ReverseMovementBatch::class)(Stock::receiveUnits($this->phone, $this->wh, ['A'])->batch);

    expect(fn () => app(ReverseMovementBatch::class)($lost->batch))->toThrow(InvalidStockUnit::class, 'moved again since')
        ->and(Stock::onHand($this->phone))->toBe('0.000000');

    app(ReverseMovementBatch::class)($sale->batch);
    expect(($this->state)('A'))->toBe(['in_stock', 'WH1', '10.000000']);
});

it('refuses to reverse an old receipt of a unit received again at another cost', function () {
    $first = Stock::receiveUnits($this->phone, $this->wh, ['A'], '10');
    Stock::issueUnits($this->phone, $this->wh, ['A']);
    $second = Stock::receiveUnits($this->phone, $this->wh, ['A'], '12');

    expect(fn () => app(ReverseMovementBatch::class)($first->batch))->toThrow(InvalidStockUnit::class, 'moved again since');

    app(ReverseMovementBatch::class)($second->batch);
    expect(($this->state)('A'))->toBe(['registered', null, null]);
});

it('keeps a reserved unit in the building', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A'], '10');
    ($this->unit)('A')->forceFill(['status' => StockUnitStatus::Reserved])->save();

    expect(fn () => Stock::issueUnits($this->phone, $this->wh, ['A']))->toThrow(InvalidStockUnit::class, 'reserved');

    Stock::transferUnits($this->phone, $this->wh, $this->shop, ['A']);
    expect(($this->state)('A'))->toBe(['reserved', 'SHOP', '10.000000'])
        ->and(app(UnitRebuilder::class)->drift())->toBe([]);
});

it('replays retried receipts, and refuses the key for other units', function () {
    $options = new PostingOptions(idempotencyKey: 'grn-1');
    $receive = fn (array $units) => Stock::receiveUnits($this->phone, $this->wh, $units, '10', $options);
    $first = $receive(['A', 'B']);
    Stock::issueUnits($this->phone, $this->wh, ['A']); // the retry must not depend on where they are now

    expect($first->replayed)->toBeFalse()
        ->and($receive(['a', 'B'])->replayed)->toBeTrue()
        ->and(fn () => $receive(['A', 'C']))->toThrow(IdempotencyKeyConflict::class)
        ->and(fn () => $receive(['A']))->toThrow(IdempotencyKeyConflict::class)
        ->and(fn () => $receive(['A', 'B', 'C']))->toThrow(IdempotencyKeyConflict::class)
        ->and(StockUnit::query()->count())->toBe(2);

    // After a correction the old number means nothing, but the unit itself still matches.
    $unit = app(UpdateStockUnit::class)(($this->unit)('A'), ['serial_number' => 'A-NEW']);
    expect($receive([$unit, 'B'])->replayed)->toBeTrue()
        ->and(fn () => $receive(['A', 'B']))->toThrow(IdempotencyKeyConflict::class);

    // A key used for a plain product can't be replayed with units.
    $pen = Stock::variant(['name' => 'Pen']);
    Stock::receive($pen, $this->wh, 1, '1', new PostingOptions(idempotencyKey: 'pen'));
    expect(fn () => Stock::receiveUnits($pen, $this->wh, ['X'], '1', new PostingOptions(idempotencyKey: 'pen')))->toThrow(IdempotencyKeyConflict::class);
});

it('tells units apart in the ledger\'s own idempotency check', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A', 'B'], '10');
    $post = fn (string $serial) => app(StockLedger::class)->post(new MovementBatch(MovementType::Issue, [
        new PlannedMovement($this->phone, $this->wh, Location::system(LocationUsage::Customer), Quantity::of(1), unit: ($this->unit)($serial)),
    ], new PostingOptions(idempotencyKey: 'issue')));
    $post('A');

    expect($post('A')->replayed)->toBeTrue()
        ->and(fn () => $post('B'))->toThrow(IdempotencyKeyConflict::class);
});

it('carries units through adjustments and their reversal', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A'], '10');
    app(RegisterStockUnits::class)($this->phone, ['FOUND']);
    $adjustment = app(CreateAdjustment::class)(new AdjustmentData($this->wh, [
        new AdjustmentLineData($this->phone, -1, unit: 'A'),
        new AdjustmentLineData($this->phone, 1, '8', unit: 'FOUND'),
    ]));
    app(PostAdjustment::class)($adjustment);
    expect(($this->state)('A')[0])->toBe('written_off')
        ->and(($this->state)('FOUND'))->toBe(['in_stock', 'WH1', '8.000000']);

    app(ReverseMovementBatch::class)($adjustment->batch);
    expect(($this->state)('A'))->toBe(['in_stock', 'WH1', '10.000000'])
        ->and(($this->state)('FOUND'))->toBe(['registered', null, null]);

    $create = fn (int $delta, ?string $unit) => app(CreateAdjustment::class)(new AdjustmentData($this->wh, [new AdjustmentLineData($this->phone, $delta, unit: $unit)]));
    expect(fn () => $create(-2, 'A'))->toThrow(InvalidStockUnit::class, 'one serial unit')
        ->and(fn () => $create(1, null))->toThrow(InvalidMovement::class, 'needs a serial unit')
        ->and(fn () => $create(1, 'UNREGISTERED'))->toThrow(InvalidStockUnit::class, 'no serial');
});

it('treats a retried quick adjustment for another unit as a conflict', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A', 'B'], '10');
    $options = new PostingOptions(idempotencyKey: 'adj-1');
    $adjust = fn (string $unit) => app(AdjustStock::class)($this->phone, $this->wh, -1, options: $options, unit: $unit);
    $first = $adjust('A');

    expect($adjust('A')->is($first))->toBeTrue()
        ->and(fn () => $adjust('B'))->toThrow(IdempotencyKeyConflict::class)
        ->and(Stock::onHand($this->phone, $this->wh))->toBe('1.000000');
});

it('transfers units through transit with one missing, then reverses it all', function (TransferResolution $resolution) {
    Stock::receiveUnits($this->phone, $this->wh, ['A'], '10');
    Stock::receiveUnits($this->phone, $this->wh, ['B'], '30');
    $transfer = app(CreateTransfer::class)(new TransferData($this->wh, $this->shop, [
        new TransferLineData($this->phone, 1, unit: 'A'),
        new TransferLineData($this->phone, 1, unit: 'B'),
    ]));
    app(ShipTransfer::class)($transfer);
    $rows = InTransitReport::make()->rows();

    expect(($this->state)('A')[0])->toBe('in_transit')
        ->and($rows->pluck('serial')->all())->toBe(['A', 'B'])
        ->and($rows->pluck('outstandingValue')->all())->toBe(['10.000000', '30.000000'])
        ->and(fn () => Stock::issueUnits($this->phone, $this->wh, ['A']))->toThrow(SerialNotAtLocation::class);

    app(ReceiveTransfer::class)($transfer, [$transfer->lines()->orderBy('id')->value('id') => 1]);
    app(ResolveTransferDiscrepancy::class)($transfer, $resolution);

    expect(($this->state)('A'))->toBe(['in_stock', 'SHOP', '10.000000'])
        ->and(array_slice(($this->state)('B'), 0, 1))->toBe([$resolution === TransferResolution::Loss ? 'written_off' : 'in_stock'])
        ->and(($this->state)('B')[2])->toBe('30.000000');

    app(ReverseTransfer::class)($transfer);
    expect(($this->state)('A'))->toBe(['in_stock', 'WH1', '10.000000'])
        ->and(($this->state)('B'))->toBe(['in_stock', 'WH1', '30.000000'])
        ->and(app(LevelRebuilder::class)->drift())->toBe([])
        ->and(app(UnitRebuilder::class)->drift())->toBe([])
        ->and(fn () => app(CreateTransfer::class)(new TransferData($this->wh, $this->shop, [new TransferLineData($this->phone, 2, unit: 'A')])))->toThrow(InvalidStockUnit::class);
})->with([[TransferResolution::Loss], [TransferResolution::Return]]);

it('notes a lot on a unit without splitting its stock', function () {
    config(['inventory.features.lots' => true]);
    $lot = app(CreateLot::class)($this->phone, new LotData('L1', expiresAt: '2020-01-01'));
    app(CreateLot::class)($this->phone, new LotData('L2'));
    $posted = Stock::receiveUnits($this->phone, $this->wh, [new StockUnitData('A', 'L1'), 'B'], '10');

    expect(($this->unit)('A')->lot_id)->toBe($lot->id)
        ->and($posted->movements->pluck('lot_id')->all())->toBe([null, null])
        ->and(Stock::onHand($this->phone, $this->wh))->toBe('2.000000')
        ->and(fn () => Stock::receiveUnits($this->phone, $this->wh, [new StockUnitData('C', 'NOPE')]))->toThrow(InvalidLot::class, 'no lot');

    Stock::issueUnits($this->phone, $this->wh, ['A']);
    expect(fn () => Stock::receiveUnits($this->phone, $this->wh, [new StockUnitData('A', 'L2')]))->toThrow(InvalidStockUnit::class, 'different lot');
    Stock::receiveUnits($this->phone, $this->wh, [new StockUnitData('A', 'L1')]);
    expect(($this->state)('A')[0])->toBe('in_stock');
});

it('locks the tracking type once a unit exists', function () {
    app(RegisterStockUnits::class)($this->phone, ['A']);

    expect(fn () => app(ChangeTrackingType::class)($this->phone->product, TrackingType::Quantity))->toThrow(TrackingTypeLocked::class);
});

it('leaves serial products out of counts and opening stock until they are supported', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['A'], '10');
    $pen = Stock::variant(['name' => 'Pen']);
    Stock::receive($pen, $this->wh, 3, '1');

    $count = app(CreateStockCount::class)(new StockCountData($this->wh));
    app(StartStockCount::class)($count);
    expect($count->lines()->pluck('variant_id')->all())->toBe([$pen->id])
        ->and(fn () => app(RecordCount::class)($count, new CountEntryData($this->phone, 1)))->toThrow(InvalidMovement::class, 'serial');

    try {
        app(ImportOpeningStock::class)([new OpeningStockRow($this->phone, $this->wh, 1)]);
        $this->fail('The import should have been refused.');
    } catch (OpeningStockImportFailed $e) {
        expect(json_encode($e->context()))->toContain('serial-tracked');
    }
});

it('never takes an accented serial for the plain one', function () {
    Stock::receiveUnits($this->phone, $this->wh, ['E1'], '10');

    try {
        Stock::receiveUnits($this->phone, $this->wh, ['É1'], '10');
    } catch (InvalidStockUnit) {
        // MySQL's collation makes the numbers clash: refused, not merged.
    }

    expect(($this->unit)('E1')->movements()->count())->toBe(1);
});
