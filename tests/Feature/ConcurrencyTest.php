<?php

use Eloysium\Inventory\Actions\Catalog\ChangeTrackingType;
use Eloysium\Inventory\Actions\Catalog\RegisterStockUnits;
use Eloysium\Inventory\Actions\Catalog\UpdateLot;
use Eloysium\Inventory\Actions\Catalog\UpdateStockUnit;
use Eloysium\Inventory\Actions\Documents\CreateAdjustment;
use Eloysium\Inventory\Actions\Documents\CreateStockCount;
use Eloysium\Inventory\Actions\Documents\CreateTransfer;
use Eloysium\Inventory\Actions\Documents\ReceiveTransfer;
use Eloysium\Inventory\Actions\Documents\RecordCount;
use Eloysium\Inventory\Actions\Documents\ResolveTransferDiscrepancy;
use Eloysium\Inventory\Actions\Documents\ReverseTransfer;
use Eloysium\Inventory\Actions\Documents\ShipTransfer;
use Eloysium\Inventory\Actions\Documents\StartStockCount;
use Eloysium\Inventory\Actions\Stock\AdjustStock;
use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Data\AdjustmentData;
use Eloysium\Inventory\Data\AdjustmentLineData;
use Eloysium\Inventory\Data\CountEntryData;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Data\StockCountData;
use Eloysium\Inventory\Data\TransferData;
use Eloysium\Inventory\Data\TransferLineData;
use Eloysium\Inventory\Database\Seeders\SystemLocationsSeeder;
use Eloysium\Inventory\Database\Seeders\UnitsSeeder;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Enums\TransferResolution;
use Eloysium\Inventory\Exceptions\InsufficientStock;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\SerialNotAtLocation;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\StockAdjustmentLine;
use Eloysium\Inventory\Models\StockCountLine;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockTransferLine;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Tests\Fixtures\Stock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/*
 * Two processes, two connections, real row locks: only meaningful on MySQL
 * and Postgres (SQLite serializes whole-database writes). The data must be
 * committed for the second connection to see it, so these tests leave the
 * RefreshDatabase transaction and force a fresh migration afterwards.
 */
beforeEach(function () {
    $driver = DB::connection()->getDriverName();

    if (! in_array($driver, ['mysql', 'pgsql'], true) || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('Needs MySQL or Postgres and the pcntl and posix extensions.');
    }

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    // The seeders ran inside the transaction just rolled back.
    $this->seed([SystemLocationsSeeder::class, UnitsSeeder::class]);
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    RefreshDatabaseState::$migrated = false; // the next test migrates the committed rows away
    DB::beginTransaction(); // balances RefreshDatabase's rollback
});

/**
 * Fork a child that runs $child once the parent calls the returned "go"
 * callback, and returns its result through a file. The parent must call
 * $wait to collect it; a child left behind is killed.
 *
 * @return array{go: Closure(): void, wait: Closure(): string}
 */
function forkChild(Closure $child): array
{
    $dir = sys_get_temp_dir().'/inventory-race-'.getmypid().'-'.bin2hex(random_bytes(4));
    mkdir($dir);

    DB::disconnect();
    $pid = pcntl_fork();

    if ($pid === -1) {
        throw new RuntimeException('fork failed');
    }

    if ($pid === 0) {
        DB::purge();
        $deadline = microtime(true) + 30;

        while (! file_exists("{$dir}/go") && microtime(true) < $deadline) {
            usleep(5_000);
        }

        try {
            $result = (string) $child();
        } catch (Throwable $e) {
            $result = 'error: '.$e::class.' '.$e->getMessage();
        }

        file_put_contents("{$dir}/result", $result);
        posix_kill(getmypid(), SIGKILL); // skip the test runner's shutdown handlers
    }

    $reaped = false;

    $cleanup = function () use ($dir, $pid, &$reaped): void {
        if (! $reaped) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            $reaped = true;
        }

        @unlink("{$dir}/go");
        @unlink("{$dir}/result");
        @rmdir($dir);
    };

    // Kill the child however the parent's test ends.
    test()->beforeApplicationDestroyed($cleanup);

    return [
        'go' => fn () => touch("{$dir}/go"),
        'wait' => function () use ($dir, $pid, &$reaped, $cleanup): string {
            pcntl_waitpid($pid, $status);
            $reaped = true;
            $result = (string) @file_get_contents("{$dir}/result");
            $cleanup();

            return $result;
        },
    ];
}

it('lets exactly one of two concurrent issues take the last unit', function () {
    $variant = Stock::variant();
    $wh = Stock::location('WH1');
    Stock::receive($variant, $wh, 1, '5');

    $child = forkChild(function () use ($variant, $wh) {
        try {
            Stock::issue($variant, $wh, 1);

            return 'issued';
        } catch (InsufficientStock) {
            return 'insufficient';
        }
    });

    // Take the unit inside an open transaction, let the child block on the locks, then commit.
    DB::beginTransaction();
    Stock::issue($variant, $wh, 1);
    ($child['go'])();
    usleep(500_000);
    DB::commit();

    expect(($child['wait'])())->toBe('insufficient')
        ->and(Stock::onHand($variant, $wh))->toBe('0.000000')
        ->and(StockMovement::query()->where('type', MovementType::Issue)->count())->toBe(1);
});

it('replays a concurrent duplicate request instead of failing its stock check', function () {
    $variant = Stock::variant();
    $wh = Stock::location('WH1');
    Stock::receive($variant, $wh, 1, '5');
    $options = new PostingOptions(idempotencyKey: 'issue-last-unit');

    $child = forkChild(function () use ($variant, $wh, $options) {
        return Stock::issue($variant, $wh, 1, $options)->replayed ? 'replayed' : 'posted again';
    });

    DB::beginTransaction();
    $first = Stock::issue($variant, $wh, 1, $options);
    ($child['go'])();
    usleep(500_000);
    DB::commit();

    expect(($child['wait'])())->toBe('replayed')
        ->and($first->replayed)->toBeFalse()
        ->and(Stock::onHand($variant, $wh))->toBe('0.000000');
});

it('creates level rows for different variants concurrently without deadlocks', function () {
    $wh = Stock::location('WH1');
    $variants = [];

    for ($i = 0; $i < 60; $i++) {
        $variants[] = Stock::variant(['name' => "Item {$i}"]);
    }

    // Adjacent ids, so each pair of receipts inserts into the same index gap.
    $pairs = array_chunk($variants, 2);
    $barrier = sys_get_temp_dir().'/inventory-barrier-'.getmypid().'-'.bin2hex(random_bytes(4));
    mkdir($barrier);

    // Both processes meet before every receipt, so their postings overlap.
    // Each receipt runs inside an outer transaction, so the ledger does not
    // retry: a deadlock would surface as an error.
    $receiveAll = function (int $side) use ($pairs, $wh, $barrier): string {
        foreach ($pairs as $i => $pair) {
            touch("{$barrier}/{$side}-{$i}");
            $deadline = microtime(true) + 10;

            while (! file_exists("{$barrier}/".(1 - $side)."-{$i}") && microtime(true) < $deadline) {
                usleep(500);
            }

            DB::transaction(fn () => Stock::receive($pair[$side], $wh, 1, '1'));
        }

        return 'ok';
    };

    try {
        $child = forkChild(fn () => $receiveAll(1));
        ($child['go'])();

        try {
            $parent = $receiveAll(0);
        } catch (Throwable $e) {
            $parent = 'error: '.$e::class.' '.$e->getMessage();
        }

        expect($parent)->toBe('ok')
            ->and(($child['wait'])())->toBe('ok');
    } finally {
        array_map('unlink', glob("{$barrier}/*") ?: []);
        @rmdir($barrier);
    }

    foreach ($variants as $variant) {
        expect(Stock::onHand($variant, $wh))->toBe('1.000000');
    }
});

it('hands out numbers for a brand-new sequence concurrently without deadlocks', function () {
    $rounds = 60;
    $sides = [0, 1, 2]; // three: two waiters are needed to catch a shared-to-exclusive lock upgrade
    $barrier = sys_get_temp_dir().'/inventory-barrier-'.getmypid().'-'.bin2hex(random_bytes(4));
    mkdir($barrier);

    // All processes meet before every round, then race to create the same key.
    // The outer transaction disables retries: a deadlock would surface as an error.
    $takeAll = function (int $side) use ($rounds, $sides, $barrier): string {
        $numbers = [];

        for ($i = 0; $i < $rounds; $i++) {
            touch("{$barrier}/{$side}-{$i}");
            $deadline = microtime(true) + 10;

            foreach ($sides as $other) {
                while (! file_exists("{$barrier}/{$other}-{$i}") && ! file_exists("{$barrier}/failed") && microtime(true) < $deadline) {
                    usleep(100);
                }
            }

            try {
                $numbers[] = DB::transaction(fn () => app(NumberGenerator::class)->next("race-{$i}"));
            } catch (Throwable $e) {
                touch("{$barrier}/failed"); // the other sides stop waiting for this one

                return 'error: '.$e::class.' '.$e->getMessage();
            }
        }

        return implode(',', $numbers);
    };

    try {
        $children = [forkChild(fn () => $takeAll(1)), forkChild(fn () => $takeAll(2))];

        foreach ($children as $child) {
            ($child['go'])();
        }

        $results = [$takeAll(0)];

        foreach ($children as $child) {
            $results[] = ($child['wait'])();
        }
    } finally {
        array_map('unlink', glob("{$barrier}/*") ?: []);
        @rmdir($barrier);
    }

    foreach ($results as $result) {
        expect($result)->not->toContain('error');
    }

    $numbers = array_map(fn (string $result) => explode(',', $result), $results);

    // Every round hands out 1, 2 and 3, one to each side.
    for ($i = 0; $i < $rounds; $i++) {
        expect(array_column($numbers, $i))->toEqualCanonicalizing(['000001', '000002', '000003']);
    }
});

/**
 * Runs $first in a transaction and pauses it at the first $event of
 * $pauseOn, until a second process has started $second and had time to reach
 * its locks. Neither side retries, so a deadlock surfaces as an error.
 *
 * @param  class-string<Model>  $pauseOn
 * @return array{string, string} What each side ended with.
 */
function interleave(Closure $first, string $pauseOn, string $event, Closure $second): array
{
    $started = sys_get_temp_dir().'/inventory-started-'.getmypid().'-'.bin2hex(random_bytes(4));

    $attempt = function (Closure $work): string {
        try {
            DB::transaction($work);

            return 'ok';
        } catch (InvalidMovement $e) {
            return 'refused: '.$e->getMessage();
        } catch (Throwable $e) {
            return 'error: '.$e::class.' '.$e->getMessage();
        }
    };

    $child = forkChild(function () use ($attempt, $second, $started): string {
        DB::connection()->getPdo();
        touch($started);

        return $attempt($second);
    });

    $paused = false;
    $pauseOn::{$event}(function () use ($child, $started, &$paused): void {
        if ($paused) {
            return;
        }

        $paused = true;
        ($child['go'])();
        $deadline = microtime(true) + 10;

        while (! file_exists($started) && microtime(true) < $deadline) {
            usleep(1_000);
        }

        expect(file_exists($started))->toBeTrue('The second process never started.');
        usleep(400_000);
    });

    try {
        $result = $attempt($first);
        expect($paused)->toBeTrue('The first process never reached the pause.');

        return [$result, ($child['wait'])()];
    } finally {
        @unlink($started);
    }
}

/** @param  list<Variant>  $variants  Received in one batch, which locks them in id order. */
function receiveAll(array $variants, Location $to): void
{
    app(StockLedger::class)->post(new MovementBatch(MovementType::Receipt, array_map(
        fn (Variant $v) => new PlannedMovement($v, Location::system(LocationUsage::Supplier), $to, Quantity::of(1)),
        $variants,
    )));
}

it('creates documents while a posting locks the same variants in another order', function (string $document) {
    [$first, $second] = [Stock::variant(['name' => 'First']), Stock::variant(['name' => 'Second'])];
    [$a, $b] = [Stock::location('WH1'), Stock::location('WH2')];

    // Lines go in as second, then first; the ledger locks first, then second.
    // A count's lines follow its locations, so stock the second variant in the first one.
    if ($document === 'count') {
        $root = Stock::location('ROOT');
        $bins = [Stock::location('A', $root), Stock::location('B', $root)];
        Stock::receive($second, $bins[0], 1, '1');
        Stock::receive($first, $bins[1], 1, '1');
    }

    [$create, $line] = match ($document) {
        'adjustment' => [fn () => app(CreateAdjustment::class)(new AdjustmentData($a, [new AdjustmentLineData($second, 1), new AdjustmentLineData($first, 1)])), StockAdjustmentLine::class],
        'transfer' => [fn () => app(CreateTransfer::class)(new TransferData($a, $b, [new TransferLineData($second, 1), new TransferLineData($first, 1)])), StockTransferLine::class],
        'count' => [fn () => app(CreateStockCount::class)(new StockCountData($root)), StockCountLine::class],
    };

    expect(interleave($create, $line, 'created', fn () => receiveAll([$first, $second], $a)))->toBe(['ok', 'ok']);
})->with(['adjustment', 'transfer', 'count']);

it('reverses a transfer whose legs moved different variants while a posting locks them all', function () {
    [$first, $second] = [Stock::variant(['name' => 'First']), Stock::variant(['name' => 'Second'])];
    [$a, $b] = [Stock::location('WH1'), Stock::location('WH2')];
    receiveAll([$first, $second], $a);

    // The first variant arrives, the second is lost: the resolve leg holds only the second.
    $transfer = app(CreateTransfer::class)(new TransferData($a, $b, [new TransferLineData($first, 1), new TransferLineData($second, 1)]));
    app(ShipTransfer::class)($transfer);
    app(ReceiveTransfer::class)($transfer, [$transfer->lines()->where('variant_id', $first->id)->value('id') => 1]);
    app(ResolveTransferDiscrepancy::class)($transfer, TransferResolution::Loss);

    $results = interleave(fn () => app(ReverseTransfer::class)($transfer), StockMovement::class, 'created', fn () => receiveAll([$first, $second], $a));

    expect($results)->toBe(['ok', 'ok'])
        ->and(Stock::onHand($first, $a))->toBe('2.000000')
        ->and(Stock::onHand($second, $a))->toBe('2.000000');
});

it('refuses an adjustment in a frozen location while an unlisted variant is being counted there', function () {
    $wh = Stock::location('WH1');
    Stock::receive(Stock::variant(['name' => 'Listed']), $wh, 1, '1');
    $found = Stock::variant(['name' => 'Found']);
    $count = app(CreateStockCount::class)(new StockCountData($wh, freezeLocation: true));
    app(StartStockCount::class)($count);

    [$recorded, $adjusted] = interleave(
        fn () => app(RecordCount::class)($count, new CountEntryData($found, 1)),
        StockCountLine::class, 'creating',
        fn () => app(AdjustStock::class)($found, $wh, 1),
    );

    expect($recorded)->toBe('ok')->and($adjusted)->toStartWith('refused: ')->toContain('frozen');
});

it('creates a lot once when two receipts bring it in together', function () {
    $variant = Stock::batchVariant();
    $wh = Stock::location('WH1');
    $receive = fn () => Stock::receive($variant, $wh, 1, '1', lot: 'NEW');

    expect(interleave($receive, Lot::class, 'created', $receive))->toBe(['ok', 'ok'])
        ->and(Lot::query()->count())->toBe(1)
        ->and(Stock::onHand($variant, $wh, lot: 'NEW'))->toBe('2.000000');
});

it('replays a duplicate receipt that would create the same lot', function () {
    $variant = Stock::batchVariant();
    $wh = Stock::location('WH1');
    $receive = fn () => Stock::receive($variant, $wh, 1, '1', new PostingOptions(idempotencyKey: 'grn'), 'NEW');

    expect(interleave($receive, Lot::class, 'created', $receive))->toBe(['ok', 'ok'])
        ->and(Stock::onHand($variant, $wh, lot: 'NEW'))->toBe('1.000000');
});

it('does not change the tracking type under a posting, or post under a change', function (string $firstIs) {
    config(['inventory.features.lots' => true]);
    $variant = Stock::variant();
    $wh = Stock::location('WH1');
    $change = fn () => app(ChangeTrackingType::class)($variant->product->fresh(), TrackingType::Batch);
    $receive = fn () => Stock::receive($variant, $wh, 1, '1');

    [$first, $second] = $firstIs === 'change'
        ? interleave($change, Product::class, 'updated', $receive)
        // Paused after the product recheck and before the movement exists.
        : interleave($receive, StockLevel::class, 'retrieved', $change);

    expect($first)->toBe('ok')
        ->and($second)->toContain($firstIs === 'change' ? 'changed in the meantime' : 'TrackingTypeLocked');
})->with(['change', 'receipt']);

it('updates and issues a lot in one transaction while another issue runs', function () {
    $variant = Stock::batchVariant();
    $wh = Stock::location('WH1');
    Stock::receive($variant, $wh, 5, '1', lot: 'A');
    $lot = Lot::query()->sole();
    $issue = fn () => Stock::issue($variant, $wh, 1, lot: $lot);

    $results = interleave(function () use ($lot, $issue) {
        app(UpdateLot::class)($lot, ['expires_at' => '2099-01-01']);
        $issue();
    }, Lot::class, 'updated', $issue);

    expect($results)->toBe(['ok', 'ok'])->and(Stock::onHand($variant, $wh))->toBe('3.000000');
});

it('lets only one of two processes issue the same serial', function () {
    $variant = Stock::serialVariant();
    $wh = Stock::location('WH1');
    Stock::receiveUnits($variant, $wh, ['A', 'B'], '1');
    $issue = fn () => Stock::issueUnits($variant, $wh, ['A']);

    [$first, $second] = interleave($issue, StockMovement::class, 'created', $issue);

    expect($first)->toBe('ok')->and($second)->toContain('SerialNotAtLocation')
        ->and(Stock::onHand($variant, $wh))->toBe('1.000000');
});

it('registers and receives a new serial once when two receipts bring it in together', function () {
    $variant = Stock::serialVariant();
    $wh = Stock::location('WH1');
    $receive = fn () => Stock::receiveUnits($variant, $wh, ['NEW'], '1');

    [$first, $second] = interleave($receive, StockUnit::class, 'created', $receive);

    expect($first)->toBe('ok')->and($second)->toContain('SerialNotAtLocation')->toContain('already in stock')
        ->and(StockUnit::query()->count())->toBe(1)
        ->and(Stock::onHand($variant, $wh))->toBe('1.000000');
});

it('replays a duplicate receipt that would register the same serials', function () {
    $variant = Stock::serialVariant();
    $wh = Stock::location('WH1');
    $receive = fn () => Stock::receiveUnits($variant, $wh, ['A', 'B'], '1', new PostingOptions(idempotencyKey: 'grn'));

    expect(interleave($receive, StockUnit::class, 'created', $receive))->toBe(['ok', 'ok'])
        ->and(Stock::onHand($variant, $wh))->toBe('2.000000');
});

it('receives new serials of neighbouring variants together without deadlocks', function () {
    [$first, $second] = [Stock::serialVariant(['name' => 'First']), Stock::serialVariant(['name' => 'Second'])];
    $wh = Stock::location('WH1');

    expect(interleave(
        fn () => Stock::receiveUnits($first, $wh, ['A', 'B', 'C'], '1'),
        StockUnit::class, 'created',
        fn () => Stock::receiveUnits($second, $wh, ['A', 'B', 'C'], '1'),
    ))->toBe(['ok', 'ok'])->and(StockUnit::query()->count())->toBe(6);
});

it('keeps a serial correction and a movement of the same unit apart', function () {
    $variant = Stock::serialVariant();
    $wh = Stock::location('WH1');
    Stock::receiveUnits($variant, $wh, ['A'], '1');
    $unit = StockUnit::query()->sole();

    $results = interleave(
        fn () => app(UpdateStockUnit::class)($unit, ['serial_number' => 'A2']),
        StockUnit::class, 'updated',
        fn () => Stock::issueUnits($variant, $wh, [$unit->id]),
    );

    expect($results)->toBe(['ok', 'ok'])
        ->and($unit->fresh()->serial_number)->toBe('A2')
        ->and($unit->fresh()->status->value)->toBe('issued');
});

it('does not change the tracking type while units are being registered', function () {
    $variant = Stock::serialVariant();

    [$first, $second] = interleave(
        fn () => app(RegisterStockUnits::class)($variant, ['A']),
        StockUnit::class, 'created',
        fn () => app(ChangeTrackingType::class)($variant->product->fresh(), TrackingType::Quantity),
    );

    expect($first)->toBe('ok')->and($second)->toContain('TrackingTypeLocked');
});

it('sees that a unit is in stock at a location newer than the transaction\'s snapshot', function () {
    $variant = Stock::serialVariant();
    $wh = Stock::location('WH1');
    Stock::receiveUnits($variant, $wh, ['A'], '1');

    $child = forkChild(function () use ($variant, $wh) {
        Stock::transferUnits($variant, $wh, Stock::location('NEW'), ['A']);

        return 'moved';
    });

    DB::beginTransaction();
    StockUnit::query()->count(); // takes the snapshot
    ($child['go'])();
    expect(($child['wait'])())->toBe('moved')
        ->and(fn () => Stock::receiveUnits($variant, $wh, ['A'], '1'))->toThrow(SerialNotAtLocation::class, 'already in stock');
});
