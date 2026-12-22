<?php

use Eloysium\Inventory\Actions\Catalog\ArchiveLocation;
use Eloysium\Inventory\Actions\Catalog\CreateLocation;
use Eloysium\Inventory\Actions\Catalog\MoveLocation;
use Eloysium\Inventory\Actions\Catalog\UpdateLocation;
use Eloysium\Inventory\Data\LocationData;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Support\LocationPaths;

function loc(string $code, LocationType $type = LocationType::Warehouse, ?Location $parent = null): Location
{
    return app(CreateLocation::class)(new LocationData($code, $code, $type, $parent?->id));
}

it('builds a tree with normalized materialized paths', function () {
    $wh = loc(' wh1 ');
    $zone = loc('a', LocationType::Zone, $wh);
    $bin = loc('01-03', LocationType::Bin, $zone);

    expect($wh->full_code)->toBe('WH1')
        ->and($bin->full_code)->toBe('WH1/A/01-03')
        ->and($wh->descendants()->pluck('full_code')->sort()->values()->all())->toBe(['WH1/A', 'WH1/A/01-03'])
        ->and($bin->isDescendantOf($wh))->toBeTrue();
});

it('does not treat underscores in codes as wildcards', function () {
    $a = loc('WH_1');
    loc('X', LocationType::Zone, $a);
    $b = loc('WHX1');
    loc('Y', LocationType::Zone, $b);

    expect($a->descendants()->pluck('full_code')->all())->toBe(['WH_1/X']);
});

it('rejects duplicate and invalid codes', function (string $code) {
    loc('WH1');

    loc($code);
})->with(['duplicate' => 'wh1', 'slash' => 'A/B', 'empty' => '  '])->throws(InvalidLocation::class);

it('rejects mismatched type and usage', function () {
    app(CreateLocation::class)(new LocationData('V', 'Virtual internal', LocationType::Virtual));
})->throws(InvalidLocation::class);

it('rejects physical locations under virtual ones', function () {
    $suppliers = Location::system(LocationUsage::Supplier);

    loc('BAD', LocationType::Bin, $suppliers);
})->throws(InvalidLocation::class);

it('moves a subtree and rewrites descendant paths', function () {
    $wh1 = loc('WH1');
    $wh2 = loc('WH2');
    $zone = loc('A', LocationType::Zone, $wh1);
    $bin = loc('01', LocationType::Bin, $zone);

    app(MoveLocation::class)($zone, $wh2);

    expect($zone->fresh()->full_code)->toBe('WH2/A')
        ->and($bin->fresh()->full_code)->toBe('WH2/A/01')
        ->and($zone->fresh()->parent_id)->toBe($wh2->id);
});

it('prevents moving a location under its descendant', function () {
    $wh = loc('WH1');
    $zone = loc('A', LocationType::Zone, $wh);

    app(MoveLocation::class)($wh, $zone);
})->throws(InvalidLocation::class);

it('re-codes a location and its subtree', function () {
    $wh = loc('WH1');
    $bin = loc('01', LocationType::Bin, loc('A', LocationType::Zone, $wh));

    app(UpdateLocation::class)($wh, ['code' => 'main', 'name' => 'Main warehouse']);

    expect($wh->fresh()->full_code)->toBe('MAIN')
        ->and($wh->fresh()->name)->toBe('Main warehouse')
        ->and($bin->fresh()->full_code)->toBe('MAIN/A/01');
});

it('archives only leaf locations', function () {
    $wh = loc('WH1');
    $zone = loc('A', LocationType::Zone, $wh);

    expect(fn () => app(ArchiveLocation::class)($wh))->toThrow(InvalidLocation::class);

    app(ArchiveLocation::class)($zone);
    app(ArchiveLocation::class)($wh->fresh());

    expect($wh->fresh()->is_active)->toBeFalse();
});

it('protects system locations', function (string $action) {
    $suppliers = Location::system(LocationUsage::Supplier);

    match ($action) {
        'update' => app(UpdateLocation::class)($suppliers, ['name' => 'x']),
        'move' => app(MoveLocation::class)($suppliers, loc('WH1')),
        'archive' => app(ArchiveLocation::class)($suppliers),
    };
})->with(['update', 'move', 'archive'])->throws(InvalidLocation::class);

it('rewrites every descendant even beyond one page', function () {
    LocationPaths::$chunkSize = 2;
    $wh = loc('WH1');
    $zone = loc('A', LocationType::Zone, $wh);
    foreach (range(1, 7) as $i) {
        loc("B{$i}", LocationType::Bin, $zone);
    }

    app(UpdateLocation::class)($wh, ['code' => 'WH9']);

    expect(Location::query()->where('full_code', 'like', 'WH1%')->count())->toBe(0)
        ->and(Location::query()->where('full_code', 'like', 'WH9/%')->count())->toBe(8);
})->after(fn () => LocationPaths::$chunkSize = 500);

it('rejects codes and paths that are too long', function () {
    expect(fn () => loc(str_repeat('A', 65)))->toThrow(InvalidLocation::class);

    $parent = loc(str_repeat('A', 64));
    $parent = loc(str_repeat('B', 64), LocationType::Zone, $parent);
    $parent = loc(str_repeat('C', 64), LocationType::Zone, $parent);
    $parent = loc(str_repeat('D', 60), LocationType::Zone, $parent); // 255 chars with separators

    loc('E', LocationType::Bin, $parent);
})->throws(InvalidLocation::class);

it('refuses archived parents', function (string $action) {
    $wh = loc('WH1');
    $other = loc('WH2');
    app(ArchiveLocation::class)($other);

    match ($action) {
        'create' => loc('A', LocationType::Zone, $other->fresh()),
        'move' => app(MoveLocation::class)(loc('Z', LocationType::Zone, $wh), $other->fresh()),
    };
})->with(['create', 'move'])->throws(InvalidLocation::class);

it('uses fresh data even when the caller holds a stale parent', function () {
    $wh1 = loc('WH1');
    $stale = loc('A', LocationType::Zone, $wh1); // full_code WH1/A in memory
    app(UpdateLocation::class)(Location::find($wh1->id), ['code' => 'MAIN']);

    $bin = loc('01', LocationType::Bin, $stale);

    expect($bin->full_code)->toBe('MAIN/A/01');
});
