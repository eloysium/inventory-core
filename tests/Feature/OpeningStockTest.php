<?php

use Eloysium\Inventory\Actions\Stock\ImportOpeningStock;
use Eloysium\Inventory\Data\OpeningStockRow;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\ProductType;
use Eloysium\Inventory\Exceptions\OpeningStockImportFailed;
use Eloysium\Inventory\Models\StockMovement;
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
