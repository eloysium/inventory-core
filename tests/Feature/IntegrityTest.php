<?php

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Actions\Catalog\RegisterStockUnits;
use Eloysium\Inventory\Actions\Stock\AdjustStock;
use Eloysium\Inventory\Actions\Stock\ReverseMovementBatch;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\StockUnitStatus;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Exceptions\InventoryException;
use Eloysium\Inventory\Ledger\LevelRebuilder;
use Eloysium\Inventory\Ledger\UnitRebuilder;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Support\Quantity;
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

it('keeps levels equal to the ledger under random operations', function (string $scope) {
    config(['inventory.costing.scope' => $scope]);
    mt_srand(20261222);
    $variants = [Stock::variant(), Stock::variant(['name' => 'B']), Stock::batchVariant(['name' => 'C']), Stock::batchVariant(['name' => 'D'])];
    $wh = Stock::location('WH');
    $bins = [Stock::location('1', $wh, LocationType::Bin), Stock::location('2', $wh, LocationType::Bin), Stock::location('3', $wh, LocationType::Bin)];
    $rebuilder = app(LevelRebuilder::class);
    $rejected = 0;

    for ($step = 0; $step < 200; $step++) {
        $v = $variants[mt_rand(0, 3)];
        $lot = $v->product->tracking_type === TrackingType::Batch ? ['L1', 'L2'][mt_rand(0, 1)] : null;
        $bin = $bins[mt_rand(0, 2)];
        $qty = mt_rand(1, 8);

        try {
            match (mt_rand(0, 5)) {
                0, 1 => Stock::receive($v, $bin, $qty, (string) mt_rand(1, 20), lot: $lot),
                2 => Stock::issue($v, $bin, $qty, lot: $lot),
                3 => Stock::transfer($v, $bin, $bins[(array_search($bin, $bins, true) + 1) % 3], $qty, $lot),
                4 => app(AdjustStock::class)($v, $bin, mt_rand(0, 1) ? $qty : -$qty, lot: $lot),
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
    expect($rejected)->toBeGreaterThan(0)->toBeLessThan(200)
        ->and(StockMovementBatch::query()->count())->toBeGreaterThan(50)
        ->and(StockLevel::query()->whereNotNull('lot_id')->count())->toBeGreaterThan(8);
})->with(['global', 'location']);

it('keeps serial units, levels and value in step under random operations', function (string $method, string $scope) {
    config(['inventory.costing.method' => $method, 'inventory.costing.scope' => $scope]);
    mt_srand(20261225);
    $v = Stock::serialVariant(['name' => 'Phone']);
    $wh = Stock::location('WH');
    $bins = [Stock::location('1', $wh, LocationType::Bin), Stock::location('2', $wh, LocationType::Bin), Stock::location('3', $wh, LocationType::Bin)];
    $rejected = 0;
    $reversed = 0;

    for ($step = 0; $step < 250; $step++) {
        $serials = array_map(fn (int $i) => "S{$i}", array_unique([mt_rand(1, 8), mt_rand(1, 8)]));
        $b = mt_rand(0, 2);

        try {
            match (mt_rand(0, 6)) {
                0, 1 => Stock::receiveUnits($v, $bins[$b], $serials, mt_rand(0, 3) ? (string) mt_rand(1, 20) : null),
                2 => Stock::issueUnits($v, $bins[$b], $serials),
                3 => Stock::transferUnits($v, $bins[$b], $bins[($b + 1) % 3], $serials),
                4 => app(AdjustStock::class)($v, $bins[$b], mt_rand(0, 1) ? 1 : -1, unit: $serials[0]),
                5, 6 => ($batch = StockMovementBatch::query()->where('type', '!=', 'reversal')->whereDoesntHave('reversal')->orderByDesc('id')->skip(mt_rand(0, 4))->first())
                    ? tap(app(ReverseMovementBatch::class)($batch), function () use (&$reversed) { $reversed++; }) : null,
            };
        } catch (InventoryException) {
            $rejected++;
        }

        $internal = array_map(fn ($bin) => $bin->id, $bins);
        $units = StockUnit::query()->whereIn('location_id', $internal)->get();
        $value = BigDecimal::zero();

        foreach (StockMovement::query()->get() as $m) {
            $value = $value->plus(in_array($m->to_location_id, $internal, true) ? $m->total_cost : '0')
                ->minus(in_array($m->from_location_id, $internal, true) ? $m->total_cost : '0');
        }

        expect(app(LevelRebuilder::class)->drift())->toBe([], "level drift after step {$step}")
            ->and(app(UnitRebuilder::class)->drift())->toBe([], "unit drift after step {$step}")
            ->and(Stock::onHand($v))->toBe((string) Quantity::of($units->count()))
            ->and($units->every(fn (StockUnit $u) => $u->status === StockUnitStatus::InStock))->toBeTrue()
            // Spec §6.1: the units' own costs add up to the ledger value.
            ->and((string) $units->reduce(fn (BigDecimal $sum, StockUnit $u) => $sum->plus($u->unit_cost), BigDecimal::zero())->toScale(6))
            ->toBe((string) $value->toScale(6), "value after step {$step}");
    }

    expect($rejected)->toBeGreaterThan(20)->toBeLessThan(230)->and($reversed)->toBeGreaterThan(10);
})->with([['weighted_average', 'global'], ['weighted_average', 'location'], ['standard', 'global']]);

it('finds and repairs drifted serial units', function () {
    $v = Stock::serialVariant();
    $wh = Stock::location('WH1');
    Stock::receiveUnits($v, $wh, ['A', 'B', 'C'], '10');
    Stock::issueUnits($v, $wh, ['B']);
    app(ReverseMovementBatch::class)(Stock::receiveUnits($v, $wh, ['D'], '10')->batch);
    app(RegisterStockUnits::class)($v, ['NEW']);
    $before = StockUnit::query()->orderBy('id')->get(['serial_number', 'location_id', 'status', 'unit_cost'])->toArray();
    $this->artisan('inventory:check-integrity')->assertSuccessful();

    DB::table('inv_stock_units')->update(['location_id' => null, 'status' => 'scrapped', 'unit_cost' => '99']);
    $this->artisan('inventory:check-integrity')->assertFailed();
    expect(app(UnitRebuilder::class)->drift())->toHaveCount(5)
        ->and(app(LevelRebuilder::class)->drift())->toBe([]);

    $this->artisan('inventory:rebuild-levels')->assertSuccessful();
    $this->artisan('inventory:check-integrity')->assertSuccessful();
    expect(StockUnit::query()->orderBy('id')->get(['serial_number', 'location_id', 'status', 'unit_cost'])->toArray())->toBe($before);
});

it('does not report a unit that moves while it is being checked', function () {
    $v = Stock::serialVariant();
    $wh = Stock::location('WH1');
    Stock::receiveUnits($v, $wh, ['A', 'B'], '10');
    DB::table('inv_stock_units')->where('serial_number', 'B')->update(['status' => 'scrapped']);
    $issued = false;

    // Issue A right after the check has read the units, before it reads their movements.
    DB::listen(function ($query) use (&$issued, $v, $wh) {
        if (! $issued && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'inv_stock_units')) {
            $issued = true;
            Stock::issueUnits($v, $wh, ['A']);
        }
    });

    expect(array_column(app(UnitRebuilder::class)->drift(), 'serial_number'))->toBe(['B'])
        ->and($issued)->toBeTrue();
});

it('does not report a level that changes while it is being checked', function () {
    $wh = Stock::location('WH1');
    [$moving, $broken] = [Stock::variant(), Stock::variant(['name' => 'Broken'])];
    Stock::receive($moving, $wh, 5);
    Stock::receive($broken, $wh, 5);
    DB::table('inv_stock_levels')->where('variant_id', $broken->id)->update(['on_hand' => '99']);
    $issued = false;

    // Issue right after the check has summed the movements, before it reads the levels.
    DB::listen(function ($query) use (&$issued, $moving, $wh) {
        if (! $issued && str_contains($query->sql, 'sum(quantity)') && str_contains($query->sql, 'from_location_id')) {
            $issued = true;
            Stock::issue($moving, $wh, 1);
        }
    });

    expect(array_column(app(LevelRebuilder::class)->drift(), 'variant_id'))->toBe([$broken->id])
        ->and($issued)->toBeTrue();
});
