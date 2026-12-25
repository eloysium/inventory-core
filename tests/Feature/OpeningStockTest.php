<?php

use Eloysium\Inventory\Actions\Catalog\ArchiveLocation;
use Eloysium\Inventory\Actions\Catalog\ArchiveProduct;
use Eloysium\Inventory\Actions\Catalog\UpdateLot;
use Eloysium\Inventory\Actions\Catalog\UpdateStockUnit;
use Eloysium\Inventory\Actions\Stock\ImportOpeningStock;
use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Data\OpeningStockRow;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Data\StockUnitData;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\ProductType;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Exceptions\OpeningStockImportFailed;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Tests\Fixtures\Stock;

beforeEach(function () {
    $this->a = Stock::variant();
    $this->b = Stock::variant(['name' => 'Gadget']);
    $this->wh = Stock::location('WH1');
    $this->bin = Stock::location('A-01', $this->wh, LocationType::Bin);
});

it('imports opening balances in one batch, by SKU and full code', function () {
    $posted = app(ImportOpeningStock::class)([
        new OpeningStockRow(strtolower($this->a->sku), 'wh1/a-01', 10, '4'),
        new OpeningStockRow($this->b->id, $this->wh->id, 2, '3'),
    ]);

    expect($posted->movements)->toHaveCount(2)
        ->and($posted->batch->type)->toBe(MovementType::Opening)
        ->and(Stock::onHand($this->a, $this->bin))->toBe('10.000000')
        ->and($this->a->fresh()->average_cost)->toBe('4.000000');
});

it('rejects the whole import and reports every bad row', function () {
    $service = Stock::variant(['name' => 'Repair', 'type' => ProductType::Service]);

    try {
        app(ImportOpeningStock::class)([
            'r1' => new OpeningStockRow($this->a->sku, 'WH1', 5, '1'),
            'r2' => new OpeningStockRow('NOPE', 'WH1', 5),
            'r3' => new OpeningStockRow($this->b->sku, 'NOWHERE', 5),
            'r4' => new OpeningStockRow($this->b->sku, 'WH1', 0),
            'r5' => new OpeningStockRow($service->id, 'WH1', 1),
            'r6' => new OpeningStockRow($this->b->sku, 'WH1', 1, 'abc'),
            'r7' => new OpeningStockRow($this->b->sku, 'WH1', 'lots'),
        ]);
        $this->fail('Expected OpeningStockImportFailed');
    } catch (OpeningStockImportFailed $e) {
        expect(array_keys($e->errors()))->toBe(['r2', 'r3', 'r4', 'r5', 'r6', 'r7'])
            ->and($e->errors()['r6'][0])->toContain('unit cost')
            ->and($e->errors()['r7'][0])->not->toContain('unit cost');
    }

    expect(StockMovement::query()->where('type', MovementType::Opening)->count())->toBe(0);
});

it('imports lots and serials, creating the missing ones', function () {
    $milk = Stock::batchVariant(['name' => 'Milk']);
    $phone = Stock::serialVariant(['name' => 'Phone']);
    Stock::receive($milk, $this->wh, 1, '2', lot: 'OLD');

    $posted = app(ImportOpeningStock::class)([
        new OpeningStockRow($milk->sku, 'WH1', 5, '2', lot: new LotData('new', expiresAt: '2030-01-31')),
        new OpeningStockRow($milk->sku, 'WH1/A-01', 3, '2', lot: 'NEW'),
        new OpeningStockRow($milk->sku, 'WH1', 4, '2', lot: 'old'),
        new OpeningStockRow($phone->sku, 'WH1', 2, '300', units: ['sn-1', new StockUnitData('SN-2')]),
        new OpeningStockRow($this->a->sku, 'WH1', 7, '1'),
    ]);

    expect($posted->movements)->toHaveCount(6)
        ->and(Lot::query()->count())->toBe(2)
        ->and(Lot::query()->where('code', 'NEW')->sole()->expires_at->toDateString())->toBe('2030-01-31')
        ->and(Stock::onHand($milk, $this->wh, lot: 'NEW'))->toBe('5.000000')
        ->and(Stock::onHand($milk, $this->bin, lot: 'NEW'))->toBe('3.000000')
        ->and(Stock::onHand($milk, $this->wh, lot: 'OLD'))->toBe('5.000000')
        ->and(Stock::onHand($phone, $this->wh))->toBe('2.000000')
        ->and(Stock::unit($phone, 'SN-1')->unit_cost)->toBe('300.000000')
        ->and(Stock::unit($phone, 'SN-2')->location_id)->toBe($this->wh->id);
});

it('creates no lots or serials when any row is invalid, and reports rows in order', function () {
    $milk = Stock::batchVariant(['name' => 'Milk']);
    $phone = Stock::serialVariant(['name' => 'Phone']);
    Stock::receiveUnits($phone, $this->wh, ['HERE'], '1');

    try {
        app(ImportOpeningStock::class)([
            'ok lot' => new OpeningStockRow($milk, $this->wh, 5, lot: new LotData('A', expiresAt: '2030-01-31')),
            'ok units' => new OpeningStockRow($phone, $this->wh, 1, units: ['S1']),
            'other expiry' => new OpeningStockRow($milk, $this->wh, 5, lot: new LotData('A', expiresAt: '2031-01-31')),
            'no lot' => new OpeningStockRow($milk, $this->wh, 5),
            'unknown lot id' => new OpeningStockRow($milk, $this->wh, 5, lot: 999),
            'expires first' => new OpeningStockRow($milk, $this->wh, 5, lot: new LotData('B', '2030-01-31', '2029-01-31')),
            'no units' => new OpeningStockRow($phone, $this->wh, 1),
            'too few' => new OpeningStockRow($phone, $this->wh, 2, units: ['S2']),
            'twice' => new OpeningStockRow($phone, $this->bin, 1, units: ['s1']),
            'in stock' => new OpeningStockRow($phone, $this->bin, 1, units: ['HERE']),
            'lot not taken' => new OpeningStockRow($this->a, $this->wh, 1, lot: 'A'),
            'units not taken' => new OpeningStockRow($this->a, $this->wh, 1, units: ['S9']),
        ]);
        $this->fail('Expected OpeningStockImportFailed');
    } catch (OpeningStockImportFailed $e) {
        expect(array_keys($e->errors()))->toBe(['other expiry', 'no lot', 'unknown lot id', 'expires first', 'no units', 'too few', 'twice', 'in stock', 'lot not taken', 'units not taken'])
            ->and($e->errors()['other expiry'][0])->toContain('different expiry date')
            ->and($e->errors()['unknown lot id'][0])->toContain('#999')
            ->and($e->errors()['twice'][0])->toContain('more than once')
            ->and($e->errors()['in stock'][0])->toContain('already in stock');
    }

    expect(Lot::query()->count())->toBe(0)
        ->and(StockUnit::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('type', MovementType::Opening)->count())->toBe(0);
});

it('replays a retried import, also after its lot and serial were corrected', function () {
    $milk = Stock::batchVariant(['name' => 'Milk']);
    $phone = Stock::serialVariant(['name' => 'Phone']);
    $import = fn (array $serials = ['S1', 'S2'], string $lot = 'A') => app(ImportOpeningStock::class)([
        new OpeningStockRow($milk, $this->wh, 5, lot: new LotData($lot, expiresAt: '2030-01-31')),
        new OpeningStockRow($phone, $this->wh, count($serials), '10', units: $serials),
    ], new PostingOptions(idempotencyKey: 'go-live'));

    $first = $import();
    app(UpdateLot::class)(Lot::query()->sole(), ['expires_at' => '2031-01-31']);
    app(UpdateStockUnit::class)(Stock::unit($phone, 'S2'), ['serial_number' => 'S2-B']);

    $again = $import(['S1', Stock::unit($phone, 'S2-B')->id]);
    expect($again->replayed)->toBeTrue()->and($again->batch->id)->toBe($first->batch->id)
        ->and(fn () => $import(['S1', 'OTHER']))->toThrow(IdempotencyKeyConflict::class)
        ->and(fn () => $import(['S1']))->toThrow(IdempotencyKeyConflict::class)
        ->and(fn () => $import(['S1', 'S2-B'], 'B'))->toThrow(IdempotencyKeyConflict::class)
        ->and(StockUnit::query()->count())->toBe(2)->and(Lot::query()->count())->toBe(1);
});

it('replays a retried import after its product and location were archived', function () {
    $import = fn (?string $key = 'go-live', int $quantity = 1) => app(ImportOpeningStock::class)(
        [new OpeningStockRow($this->a->sku, $this->bin->full_code, $quantity)], new PostingOptions(idempotencyKey: $key),
    );
    $first = $import();
    Stock::issue($this->a, $this->bin, 1);
    app(ArchiveLocation::class)($this->bin);
    app(ArchiveProduct::class)($this->a->product);

    $again = $import();
    expect($again->replayed)->toBeTrue()->and($again->batch->id)->toBe($first->batch->id)
        ->and(fn () => $import(quantity: 2))->toThrow(IdempotencyKeyConflict::class)
        ->and(fn () => $import('other'))->toThrow(OpeningStockImportFailed::class);
});

it('keeps every row of a generator that repeats its keys', function () {
    $rows = (function () {
        yield 'row' => new OpeningStockRow($this->a, $this->wh, 1);
        yield 'row' => new OpeningStockRow($this->a, $this->wh, 2);
    })();

    expect(app(ImportOpeningStock::class)($rows)->movements)->toHaveCount(2)
        ->and(Stock::onHand($this->a, $this->wh))->toBe('3.000000');
});

it('takes the dates of a new lot from any of its rows', function () {
    $milk = Stock::batchVariant(['name' => 'Milk']);

    $posted = app(ImportOpeningStock::class)([
        new OpeningStockRow($milk, $this->wh, 1, lot: 'A'),
        new OpeningStockRow($milk, $this->bin, 2, lot: new LotData('A', expiresAt: '2030-01-31')),
    ]);

    expect(Lot::query()->sole()->expires_at->toDateString())->toBe('2030-01-31')
        ->and($posted->movements->pluck('quantity')->all())->toBe(['1.000000', '2.000000']);
});

it('imports a unit sold before, even from a model loaded before the sale', function () {
    $phone = Stock::serialVariant(['name' => 'Phone']);
    Stock::receiveUnits($phone, $this->wh, ['S1'], '10');
    $stale = Stock::unit($phone, 'S1')->load('location');
    Stock::issueUnits($phone, $this->wh, ['S1']);

    app(ImportOpeningStock::class)([new OpeningStockRow($phone, $this->bin, 1, units: [$stale])]);

    expect($stale->fresh()->location_id)->toBe($this->bin->id);
});

it('reports a location that takes no stock on its row', function () {
    $this->bin->update(['is_stockable' => false]);

    try {
        app(ImportOpeningStock::class)(['r1' => new OpeningStockRow($this->a, $this->wh, 1), 'r2' => new OpeningStockRow($this->a, $this->bin, 1)]);
        $this->fail('Expected OpeningStockImportFailed');
    } catch (OpeningStockImportFailed $e) {
        expect(array_keys($e->errors()))->toBe(['r2'])->and($e->errors()['r2'][0])->toContain('WH1/A-01');
    }
});
