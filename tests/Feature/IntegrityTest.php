<?php

use Eloysium\Inventory\Actions\Stock\AdjustStock;
use Eloysium\Inventory\Actions\Stock\ReverseMovementBatch;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Exceptions\InventoryException;
use Eloysium\Inventory\Ledger\LevelRebuilder;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Tests\Fixtures\Stock;
use Illuminate\Support\Facades\DB;

it('detects and repairs drift between levels and the ledger', function () {
    $v = Stock::variant();
    $wh = Stock::location('WH1');
    Stock::receive($v, $wh, 5);

    $this->artisan('inventory:check-integrity')->assertSuccessful();

    DB::table('inv_stock_levels')->update(['on_hand' => '99']);

    $this->artisan('inventory:check-integrity')->assertFailed();
    $this->artisan('inventory:rebuild-levels')->assertSuccessful();
    $this->artisan('inventory:check-integrity')->assertSuccessful();

    expect(Stock::onHand($v, $wh))->toBe('5.000000');
});

it('compares fractional ledger sums exactly on every driver', function () {
    $v = Stock::variant(['baseUnit' => 'kg']);
    $wh = Stock::location('WH1');

    foreach (['0.1', '0.2', '0.007'] as $qty) {
        Stock::receive($v, $wh, $qty, '1');
    }
    Stock::issue($v, $wh, '0.3');

    expect(app(LevelRebuilder::class)->drift())->toBe([])
        ->and(Stock::onHand($v, $wh))->toBe('0.007000');
});

it('keeps levels equal to the ledger under random operations', function () {
    mt_srand(20261222);
    $variants = [Stock::variant(), Stock::variant(['name' => 'B']), Stock::variant(['name' => 'C'])];
    $wh = Stock::location('WH');
    $bins = [Stock::location('1', $wh, LocationType::Bin), Stock::location('2', $wh, LocationType::Bin), Stock::location('3', $wh, LocationType::Bin)];
    $rebuilder = app(LevelRebuilder::class);
    $rejected = 0;

    for ($step = 0; $step < 150; $step++) {
        $v = $variants[mt_rand(0, 2)];
        $bin = $bins[mt_rand(0, 2)];
        $qty = mt_rand(1, 8);

        try {
            match (mt_rand(0, 5)) {
                0, 1 => Stock::receive($v, $bin, $qty, (string) mt_rand(1, 20)),
                2 => Stock::issue($v, $bin, $qty),
                3 => Stock::transfer($v, $bin, $bins[(array_search($bin, $bins, true) + 1) % 3], $qty),
                4 => app(AdjustStock::class)($v, $bin, mt_rand(0, 1) ? $qty : -$qty),
                5 => ($b = StockMovementBatch::query()->where('type', '!=', 'reversal')->whereDoesntHave('reversal')->inRandomOrder()->first())
                    ? app(ReverseMovementBatch::class)($b) : null,
            };
        } catch (InventoryException) {
            $rejected++;
        }

        expect($rebuilder->drift())->toBe([], "drift after step {$step}");
        expect(StockLevel::query()->where('on_hand', '<', 0)->exists())->toBeFalse("negative stock after step {$step}");
    }

    // The run must exercise both accepted and rejected postings.
    expect($rejected)->toBeGreaterThan(0)->toBeLessThan(150)
        ->and(StockMovementBatch::query()->count())->toBeGreaterThan(50);
});
