<?php

use Eloysium\Inventory\Actions\Catalog\CreateLot;
use Eloysium\Inventory\Actions\Catalog\RegisterStockUnits;
use Eloysium\Inventory\Actions\Documents\CompleteStockCount;
use Eloysium\Inventory\Actions\Documents\CreateStockCount;
use Eloysium\Inventory\Actions\Documents\CreateTransfer;
use Eloysium\Inventory\Actions\Documents\PostStockCount;
use Eloysium\Inventory\Actions\Documents\RecordCount;
use Eloysium\Inventory\Actions\Documents\ShipTransfer;
use Eloysium\Inventory\Actions\Documents\StartStockCount;
use Eloysium\Inventory\Actions\Stock\ReverseMovementBatch;
use Eloysium\Inventory\Data\CountEntryData;
use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Data\StockCountData;
use Eloysium\Inventory\Data\TransferData;
use Eloysium\Inventory\Data\TransferLineData;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Enums\StockUnitStatus;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Exceptions\InvalidLot;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidStockUnit;
use Eloysium\Inventory\Ledger\LevelRebuilder;
use Eloysium\Inventory\Ledger\UnitRebuilder;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockCountLine;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Reports\CountVarianceReport;
use Eloysium\Inventory\Tests\Fixtures\Stock;

/* Stock counts of lots and serial units (spec §4.3). */

beforeEach(function () {
    $this->milk = Stock::batchVariant(['name' => 'Milk']);
    $this->phone = Stock::serialVariant(['name' => 'Phone']);
    $this->wh = Stock::location('WH1');
    $this->binA = Stock::location('A', $this->wh, LocationType::Bin);
    $this->binB = Stock::location('B', $this->wh, LocationType::Bin);
    $this->wh2 = Stock::location('WH2');

    $this->start = function (array $data = []): StockCount {
        $count = app(CreateStockCount::class)(new StockCountData(...array_merge(['location' => $this->wh], $data)));

        return app(StartStockCount::class)($count);
    };
    $this->lot = fn (StockCount $count, string $lot, $qty, Location $at) => app(RecordCount::class)($count, new CountEntryData($this->milk, $qty, $at, lot: $lot));
    $this->unit = fn (StockCount $count, $serial, $qty, Location $at) => app(RecordCount::class)($count, new CountEntryData($this->phone, $qty, $at, unit: $serial));
    $this->post = function (StockCount $count, bool $zeroUncounted = false, PostingOptions $options = new PostingOptions): StockCount {
        app(CompleteStockCount::class)($count);

        return app(PostStockCount::class)($count, $zeroUncounted, $options);
    };
    $this->at = fn (string $serial) => Stock::unit($this->phone, $serial)->location_id;
    $this->line = fn (StockCount $count, string $serial, Location $at): StockCountLine => $count->lines()
        ->where('stock_unit_id', Stock::unit($this->phone, $serial)->id)->where('location_id', $at->id)->sole();
    $this->virtual = Location::system(LocationUsage::Adjustment);
});

afterEach(function () {
    expect(app(LevelRebuilder::class)->drift())->toBe([])->and(app(UnitRebuilder::class)->drift())->toBe([]);
});

it('counts each lot on its own line', function () {
    Stock::receive($this->milk, $this->binA, 10, '2', lot: 'L1');
    Stock::receive($this->milk, $this->binA, 5, '2', lot: 'L2');
    $found = app(CreateLot::class)($this->milk, new LotData('L3'));

    $count = ($this->start)();
    expect($count->lines()->orderBy('id')->pluck('expected_quantity', 'lot_id')->values()->all())->toBe(['10.000000', '5.000000']);

    Stock::issue($this->milk, $this->binA, 1, lot: 'L2'); // before L2 is counted: not a loss
    ($this->lot)($count, 'l1', 8, $this->binA);
    ($this->lot)($count, 'L2', 4, $this->binA);
    ($this->lot)($count, 'L3', 3, $this->binA);
    ($this->lot)($count, 'L3', 2, $this->binA); // replaces the 3
    Stock::issue($this->milk, $this->binA, 1, lot: 'L1'); // after L1 was counted: not a loss
    ($this->post)($count);

    expect(Stock::onHand($this->milk, $this->binA, lot: 'L1'))->toBe('7.000000')
        ->and(Stock::onHand($this->milk, $this->binA, lot: 'L2'))->toBe('4.000000')
        ->and(Stock::onHand($this->milk, $this->binA, lot: 'L3'))->toBe('2.000000')
        ->and($count->lines()->count())->toBe(3)
        ->and(StockMovement::query()->where('batch_id', $count->batch_id)->pluck('lot_id')->all())
        ->toBe([Lot::query()->where('code', 'L1')->value('id'), $found->id]);

    app(ReverseMovementBatch::class)($count->fresh()->batch);
    expect(Stock::onHand($this->milk, $this->binA, lot: 'L1'))->toBe('9.000000')
        ->and(Stock::onHand($this->milk, $this->binA, lot: 'L3'))->toBe('0.000000');
});

it('requires an existing lot or unit, and one unit per line', function () {
    $pen = Stock::variant(['name' => 'Pen']);
    Stock::receiveUnits($this->phone, $this->binA, ['S1'], '10');
    $count = ($this->start)();
    $record = fn (...$entry) => fn () => app(RecordCount::class)($count, new CountEntryData(...$entry));

    expect($record($this->milk, 1))->toThrow(InvalidMovement::class, 'lot')
        ->and($record($this->milk, 1, lot: 'NOPE'))->toThrow(InvalidLot::class)
        ->and($record($pen, 1, lot: 'X'))->toThrow(InvalidLot::class)
        ->and($record($this->phone, 1))->toThrow(InvalidMovement::class, 'serial')
        ->and($record($this->phone, 1, unit: 'NOPE'))->toThrow(InvalidStockUnit::class)
        ->and($record($this->phone, 2, unit: 'S1'))->toThrow(InvalidStockUnit::class, 'one serial unit')
        ->and($record($pen, 1, unit: 'S1'))->toThrow(InvalidStockUnit::class);
});

it('writes off a missing unit and brings in found ones', function () {
    Stock::receiveUnits($this->phone, $this->binA, ['HERE', 'GONE', 'SOLD'], '10');
    Stock::issueUnits($this->phone, $this->binA, ['SOLD']);
    app(RegisterStockUnits::class)($this->phone, ['NEW']);

    $count = ($this->start)();
    expect($count->lines()->count())->toBe(2);

    ($this->unit)($count, 'HERE', 1, $this->binA);
    ($this->unit)($count, 'GONE', 0, $this->binA);
    ($this->unit)($count, 'SOLD', 1, $this->binB);
    ($this->unit)($count, 'NEW', 1, $this->binB);
    ($this->post)($count);

    expect(Stock::unit($this->phone, 'GONE')->status)->toBe(StockUnitStatus::WrittenOff)
        ->and(($this->at)('HERE'))->toBe($this->binA->id)
        ->and(($this->at)('SOLD'))->toBe($this->binB->id)
        ->and(Stock::unit($this->phone, 'SOLD')->unit_cost)->toBe('10.000000')
        ->and(($this->at)('NEW'))->toBe($this->binB->id)
        ->and(Stock::onHand($this->phone, $this->wh, descendants: true))->toBe('3.000000')
        ->and(StockMovement::query()->where('batch_id', $count->batch_id)->count())->toBe(3);

    $lost = ($this->line)($count, 'GONE', $this->binA);
    expect([$lost->system_quantity, $lost->difference_quantity, $lost->difference_cost])->toBe(['1.000000', '-1.000000', '-10.000000']);

    app(ReverseMovementBatch::class)($count->fresh()->batch);
    expect(($this->at)('GONE'))->toBe($this->binA->id)
        ->and(Stock::unit($this->phone, 'NEW')->status)->toBe(StockUnitStatus::Registered);
});

it('moves a unit found elsewhere in the counted locations, without a loss where it was', function (string $oldPlace) {
    Stock::receiveUnits($this->phone, $this->binA, ['S1'], '10');
    $count = ($this->start)();

    if ($oldPlace === 'counted as missing') {
        ($this->unit)($count, 'S1', 0, $this->binA);
    }

    ($this->unit)($count, 'S1', 1, $this->binB);
    ($this->post)($count, zeroUncounted: $oldPlace === 'zeroed');

    $movement = StockMovement::query()->where('batch_id', $count->batch_id)->sole();
    $line = ($this->line)($count, 'S1', $this->binB);
    $old = ($this->line)($count, 'S1', $this->binA);

    expect([$movement->type, $movement->from_location_id, $movement->to_location_id])->toBe([MovementType::Count, $this->binA->id, $this->binB->id])
        ->and($movement->total_cost)->toBe('10.000000')
        ->and(($this->at)('S1'))->toBe($this->binB->id)
        ->and([$line->system_quantity, $line->difference_quantity, $line->difference_cost])->toBe(['0.000000', '1.000000', '0.000000'])
        ->and($line->unit_location_id)->toBe($this->binA->id)
        ->and($old->difference_quantity)->toBe($oldPlace === 'counted as missing' ? '-1.000000' : null)
        ->and($old->difference_cost)->toBe($oldPlace === 'counted as missing' ? '0.000000' : null);

    app(ReverseMovementBatch::class)($count->fresh()->batch);
    expect(($this->at)('S1'))->toBe($this->binA->id);
})->with(['left uncounted', 'counted as missing', 'zeroed']);

it('refuses to post while a found unit is recorded outside the counted locations', function (string $where) {
    Stock::receiveUnits($this->phone, $this->wh2, ['S1', 'S2'], '10');

    if ($where === 'transit') {
        $transfer = app(CreateTransfer::class)(new TransferData($this->wh2, $this->binA, [new TransferLineData($this->phone, 1, unit: 'S1'), new TransferLineData($this->phone, 1, unit: 'S2')]));
        app(ShipTransfer::class)($transfer);
    }

    $count = ($this->start)();
    ($this->unit)($count, 'S1', 1, $this->binA);
    ($this->unit)($count, 'S2', 1, $this->binA);

    $row = CountVarianceReport::for($count)->rows()->first();
    expect($row->serial)->toBe('S1')->and($row->serialLocation)->toBe(Stock::unit($this->phone, 'S1')->location->full_code);

    app(CompleteStockCount::class)($count);
    expect(fn () => app(PostStockCount::class)($count))->toThrow(InvalidStockUnit::class, '[S2] of [')
        ->and($count->fresh()->status)->toBe(StockCountStatus::Review);

    if ($where === 'other warehouse') {
        // Once transferred, there is nothing left to correct.
        Stock::transferUnits($this->phone, $this->wh2, $this->binA, ['S1', 'S2']);
        app(PostStockCount::class)($count);
        expect($count->batch_id)->toBeNull()->and(($this->at)('S1'))->toBe($this->binA->id);
    }
})->with(['other warehouse', 'transit']);

it('leaves a unit alone when it moved after it was counted', function () {
    Stock::receiveUnits($this->phone, $this->binA, ['LOST', 'FOUND', 'BACK'], '10');
    $count = ($this->start)();
    ($this->unit)($count, 'LOST', 0, $this->binA);
    ($this->unit)($count, 'FOUND', 1, $this->binB);
    ($this->unit)($count, 'BACK', 0, $this->binA);

    Stock::issueUnits($this->phone, $this->binA, ['LOST']);
    Stock::transferUnits($this->phone, $this->binA, $this->wh2, ['FOUND']);
    Stock::transferUnits($this->phone, $this->binA, $this->binB, ['BACK']);
    Stock::transferUnits($this->phone, $this->binB, $this->binA, ['BACK']);
    ($this->post)($count);

    $line = ($this->line)($count, 'LOST', $this->binA);
    expect($count->batch_id)->toBeNull()
        ->and(Stock::unit($this->phone, 'LOST')->status)->toBe(StockUnitStatus::Issued)
        ->and(($this->at)('FOUND'))->toBe($this->wh2->id)
        ->and(($this->at)('BACK'))->toBe($this->binA->id)
        ->and([$line->difference_quantity, $line->difference_cost])->toBe(['-1.000000', '0.000000']);
});

it('keeps only the last place a unit was found', function () {
    Stock::receiveUnits($this->phone, $this->binA, ['S1'], '10');
    $count = ($this->start)();
    ($this->unit)($count, 'S1', 1, $this->binA);
    ($this->unit)($count, 'S1', 1, $this->binB);
    expect(($this->line)($count, 'S1', $this->binA)->counted_quantity)->toBeNull();

    // Taken back: the unit is uncounted again, not lost.
    ($this->unit)($count, 'S1', 0, $this->binB);
    ($this->post)($count);
    expect($count->batch_id)->toBeNull()->and(($this->at)('S1'))->toBe($this->binA->id);
});

it('writes off uncounted lots and units only when asked', function () {
    Stock::receive($this->milk, $this->binA, 4, '2', lot: 'L1');
    Stock::receiveUnits($this->phone, $this->binA, ['S1', 'S2'], '10');
    $count = ($this->start)();
    Stock::issueUnits($this->phone, $this->binA, ['S2']);
    ($this->post)($count, zeroUncounted: true);

    expect(Stock::onHand($this->milk))->toBe('0.000000')
        ->and(Stock::unit($this->phone, 'S1')->status)->toBe(StockUnitStatus::WrittenOff)
        ->and(Stock::unit($this->phone, 'S2')->status)->toBe(StockUnitStatus::Issued)
        ->and(($this->line)($count, 'S2', $this->binA)->difference_quantity)->toBe('0.000000');
});

it('replays a retried posting of lots, gains and moved units', function () {
    Stock::receive($this->milk, $this->binA, 4, '2', lot: 'L1');
    Stock::receiveUnits($this->phone, $this->binA, ['MOVED', 'LOST'], '10');
    $count = ($this->start)();
    ($this->lot)($count, 'L1', 3, $this->binA);
    ($this->unit)($count, 'MOVED', 1, $this->binB);
    ($this->unit)($count, 'LOST', 0, $this->binA);
    $options = new PostingOptions(idempotencyKey: 'count');
    ($this->post)($count, options: $options);

    Stock::issueUnits($this->phone, $this->binB, ['MOVED']); // later movements don't matter
    $again = app(PostStockCount::class)(StockCount::query()->find($count->id), options: $options);

    expect($again->batch_id)->toBe($count->batch_id)
        ->and(StockMovement::query()->where('type', MovementType::Count)->count())->toBe(3)
        ->and(fn () => app(PostStockCount::class)(StockCount::query()->find($count->id), options: new PostingOptions(idempotencyKey: 'count', reason: 'other')))
        ->toThrow(IdempotencyKeyConflict::class);
});

it('shows lots and serials in the count variance report', function () {
    Stock::receive($this->milk, $this->binA, 4, '2', lot: 'L1');
    Stock::receiveUnits($this->phone, $this->binA, ['MOVED', 'LOST'], '10');
    $count = ($this->start)();
    ($this->lot)($count, 'L1', 3, $this->binA);
    ($this->unit)($count, 'MOVED', 1, $this->binB);
    ($this->unit)($count, 'LOST', 0, $this->binA);
    ($this->post)($count);

    $report = CountVarianceReport::for($count);
    $rows = collect($report->rows()->all());
    $moved = $rows->firstWhere(fn ($row) => $row->serial === 'MOVED' && $row->location === 'WH1/B');

    expect($rows->firstWhere('lot', 'L1')->differenceCost)->toBe('-2.000000')
        ->and($moved->serialLocation)->toBe('WH1/A')
        ->and($moved->differenceCost)->toBe('0.000000')
        ->and($rows->firstWhere('serial', 'LOST')->serialLocation)->toBe('WH1/A')
        ->and($report->totals()->netCost)->toBe('-12.000000');
});

it('limits a cycle count of serials to the given variants', function () {
    $tablet = Stock::serialVariant(['name' => 'Tablet']);
    Stock::receiveUnits($this->phone, $this->binA, ['S1'], '10');
    Stock::receiveUnits($tablet, $this->binA, ['S1'], '10');

    expect(($this->start)(['variants' => [$tablet]])->lines()->pluck('variant_id')->all())->toBe([$tablet->id]);
});

it('names every serial recorded elsewhere, also when two products share a number', function () {
    $tablet = Stock::serialVariant(['name' => 'Tablet']);
    Stock::receiveUnits($this->phone, $this->wh2, ['S1'], '10');
    Stock::receiveUnits($tablet, Stock::location('WH3'), ['S1'], '10');
    $count = ($this->start)();
    ($this->unit)($count, 'S1', 1, $this->binA);
    app(RecordCount::class)($count, new CountEntryData($tablet, 1, $this->binA, unit: 'S1'));

    expect(fn () => ($this->post)($count))->toThrow(InvalidStockUnit::class, "[S1] of [{$this->phone->sku}] at [WH2], [S1] of [{$tablet->sku}] at [WH3]");
});
