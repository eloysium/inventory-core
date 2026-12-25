<?php

use Eloysium\Inventory\Actions\Catalog\ChangeTrackingType;
use Eloysium\Inventory\Actions\Catalog\RegisterStockUnits;
use Eloysium\Inventory\Actions\Catalog\UpdateLot;
use Eloysium\Inventory\Actions\Catalog\UpdateStockUnit;
use Eloysium\Inventory\Actions\Documents\CancelStockCount;
use Eloysium\Inventory\Actions\Documents\CompleteStockCount;
use Eloysium\Inventory\Actions\Documents\CreateAdjustment;
use Eloysium\Inventory\Actions\Documents\CreateStockCount;
use Eloysium\Inventory\Actions\Documents\CreateTransfer;
use Eloysium\Inventory\Actions\Documents\PostAdjustment;
use Eloysium\Inventory\Actions\Documents\PostStockCount;
use Eloysium\Inventory\Actions\Documents\ReceiveTransfer;
use Eloysium\Inventory\Actions\Documents\RecordCount;
use Eloysium\Inventory\Actions\Documents\ResolveTransferDiscrepancy;
use Eloysium\Inventory\Actions\Documents\ReverseTransfer;
use Eloysium\Inventory\Actions\Documents\ShipTransfer;
use Eloysium\Inventory\Actions\Documents\StartStockCount;
use Eloysium\Inventory\Actions\Stock\AdjustStock;
use Eloysium\Inventory\Actions\Stock\ImportOpeningStock;
use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Data\AdjustmentData;
use Eloysium\Inventory\Data\AdjustmentLineData;
use Eloysium\Inventory\Data\CountEntryData;
use Eloysium\Inventory\Data\OpeningStockRow;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Data\StockCountData;
use Eloysium\Inventory\Data\TransferData;
use Eloysium\Inventory\Data\TransferLineData;
use Eloysium\Inventory\Database\Seeders\SystemLocationsSeeder;
use Eloysium\Inventory\Database\Seeders\UnitsSeeder;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Enums\TransferResolution;
use Eloysium\Inventory\Enums\TransferStatus;
use Eloysium\Inventory\Exceptions\InsufficientStock;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\SerialNotAtLocation;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Ledger\StockLedger;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\StockAdjustment;
use Eloysium\Inventory\Models\StockAdjustmentLine;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockCountLine;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Models\StockTransfer;
use Eloysium\Inventory\Models\StockTransferLine;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Tests\Fixtures\Stock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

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

/** Waits until a transaction in this (MySQL) database is waiting for a lock. */
function waitForLockWait(): void
{
    $deadline = microtime(true) + 10;

    do {
        usleep(5_000);
        $waiting = DB::selectOne('select count(*) as n from performance_schema.data_lock_waits w
            join performance_schema.data_locks l on l.engine_lock_id = w.requesting_engine_lock_id where l.object_schema = database()')->n;
    } while ((int) $waiting === 0 && microtime(true) < $deadline);

    expect((int) $waiting)->toBeGreaterThan(0, 'The other process never waited for a lock.');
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

it('counts a unit while it is being issued, comparing with where it ends up', function (string $firstIs) {
    $variant = Stock::serialVariant();
    $wh = Stock::location('WH1');
    Stock::receiveUnits($variant, $wh, ['A'], '1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh)));
    $record = fn () => app(RecordCount::class)($count, new CountEntryData($variant, 0, unit: 'A'));
    $issue = fn () => Stock::issueUnits($variant, $wh, ['A']);

    $results = $firstIs === 'count'
        ? interleave($record, StockCountLine::class, 'updated', $issue)
        : interleave($issue, StockMovement::class, 'created', $record);

    $line = $count->lines()->sole();
    $issued = StockMovement::query()->where('type', MovementType::Issue)->sole();

    expect($results)->toBe(['ok', 'ok'])
        ->and($line->unit_location_id)->toBe($firstIs === 'count' ? $wh->id : $issued->to_location_id)
        ->and($line->unit_movement_id < $issued->id)->toBe($firstIs === 'count');

    // Either way the sale explains the missing unit.
    app(CompleteStockCount::class)($count);
    app(PostStockCount::class)($count);
    expect($count->batch_id)->toBeNull()->and(StockUnit::query()->sole()->status->value)->toBe('issued');
})->with(['count', 'issue']);

it('counts a new line for a found unit while that unit is being received', function () {
    $variant = Stock::serialVariant();
    $wh = Stock::location('WH1');
    app(RegisterStockUnits::class)($variant, ['A']);
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh)));

    expect(interleave(
        fn () => app(RecordCount::class)($count, new CountEntryData($variant, 1, unit: 'A')),
        StockCountLine::class, 'creating', // the unit is locked, the insert's foreign key locks are not taken yet
        fn () => Stock::receiveUnits($variant, $wh, ['A'], '1'),
    ))->toBe(['ok', 'ok']);

    app(CompleteStockCount::class)($count);
    app(PostStockCount::class)($count);
    expect($count->batch_id)->toBeNull()->and(Stock::onHand($variant, $wh))->toBe('1.000000');
});

it('does not write off a unit that is sold while the count is being posted', function () {
    $variant = Stock::serialVariant();
    $wh = Stock::location('WH1');
    Stock::receiveUnits($variant, $wh, ['A', 'B'], '1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh)));
    app(RecordCount::class)($count, new CountEntryData($variant, 0, unit: 'A'));
    app(RecordCount::class)($count, new CountEntryData($variant, 0, unit: 'B'));
    app(CompleteStockCount::class)($count);

    expect(interleave(
        fn () => Stock::issueUnits($variant, $wh, ['A']),
        StockMovement::class, 'created',
        fn () => app(PostStockCount::class)($count),
    ))->toBe(['ok', 'ok'])
        ->and(Stock::unit($variant, 'A')->status->value)->toBe('issued')
        ->and(Stock::unit($variant, 'B')->status->value)->toBe('written_off')
        ->and(Stock::onHand($variant, $wh))->toBe('0.000000');
});

it('posts a count of units and quantities while a posting moves the same ones', function () {
    [$pen, $phone] = [Stock::variant(['name' => 'Pen']), Stock::serialVariant()];
    $wh = Stock::location('WH1');
    Stock::receive($pen, $wh, 1, '1');
    Stock::receiveUnits($phone, $wh, ['A'], '1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh)));
    app(RecordCount::class)($count, new CountEntryData($phone, 0, unit: 'A'));
    app(RecordCount::class)($count, new CountEntryData($pen, 5));
    app(CompleteStockCount::class)($count);
    $customer = Location::system(LocationUsage::Customer);

    [$first, $second] = interleave(
        fn () => app(PostStockCount::class)($count),
        StockMovementBatch::class, 'creating', // the units are checked, the ledger has not locked anything yet
        fn () => app(StockLedger::class)->post(new MovementBatch(MovementType::Issue, [
            new PlannedMovement($pen, $wh, $customer, Quantity::of(1)),
            new PlannedMovement($phone, $wh, $customer, Quantity::of(1), unit: Stock::unit($phone, 'A')),
        ])),
    );

    expect($first)->toBe('ok')->and($second)->toContain('SerialNotAtLocation')
        ->and(Stock::onHand($pen, $wh))->toBe('5.000000')
        ->and(Stock::unit($phone, 'A')->status->value)->toBe('written_off');
});

it('imports new lots and serials of the same variants in opposite order', function () {
    [$milk, $phone] = [Stock::batchVariant(['name' => 'Milk']), Stock::serialVariant(['name' => 'Phone'])];
    $wh = Stock::location('WH1');
    $lots = new OpeningStockRow($milk, $wh, 5, '1', lot: 'NEW');
    $units = fn (string $serial) => new OpeningStockRow($phone, $wh, 1, '1', units: [$serial]);

    expect(interleave(
        fn () => app(ImportOpeningStock::class)([$units('A'), $lots]),
        StockUnit::class, 'created',
        fn () => app(ImportOpeningStock::class)([$lots, $units('B')]),
    ))->toBe(['ok', 'ok'])
        ->and(Lot::query()->count())->toBe(1)
        ->and(Stock::onHand($milk, $wh))->toBe('10.000000')
        ->and(Stock::onHand($phone, $wh))->toBe('2.000000');
});

it('replays a duplicate import that would create the same lots and serials', function () {
    [$milk, $phone] = [Stock::batchVariant(['name' => 'Milk']), Stock::serialVariant(['name' => 'Phone'])];
    $wh = Stock::location('WH1');
    $import = fn () => app(ImportOpeningStock::class)([
        new OpeningStockRow($milk, $wh, 5, '1', lot: 'NEW'),
        new OpeningStockRow($phone, $wh, 2, '1', units: ['A', 'B']),
    ], new PostingOptions(idempotencyKey: 'go-live'));

    expect(interleave($import, Lot::class, 'created', $import))->toBe(['ok', 'ok'])
        ->and(Stock::onHand($milk, $wh))->toBe('5.000000')
        ->and(Stock::onHand($phone, $wh))->toBe('2.000000');
});

it('counts a lot correctly in a transaction older than a sale', function (string $step) {
    $milk = Stock::batchVariant();
    $wh = Stock::location('WH1');
    Stock::receive($milk, $wh, 10, '1', lot: 'L1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh)));
    $record = fn () => app(RecordCount::class)($count, new CountEntryData($milk, 6, lot: 'L1'));
    $post = function () use ($count) {
        app(CompleteStockCount::class)($count);
        app(PostStockCount::class)($count);
    };
    $child = forkChild(function () use ($milk, $wh, $step, $record) {
        Stock::issue($milk, $wh, 4, lot: 'L1');
        $step === 'post' && $record();

        return 'sold';
    });

    DB::beginTransaction();
    StockMovement::query()->count(); // takes the snapshot
    ($child['go'])();
    expect(($child['wait'])())->toBe('sold');
    $step === 'record' && $record();
    $post();
    DB::commit();

    expect($count->fresh()->batch_id)->toBeNull()->and(Stock::onHand($milk, $wh))->toBe('6.000000');
})->with(['record', 'post']);

it('zeroes what an uncounted lot has left after a sale it waited for', function () {
    $milk = Stock::batchVariant();
    $wh = Stock::location('WH1');
    Stock::receive($milk, $wh, 10, '1', lot: 'L1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh)));
    app(CompleteStockCount::class)($count);

    expect(interleave(
        fn () => Stock::issue($milk, $wh, 4, lot: 'L1'),
        StockMovement::class, 'created',
        fn () => app(PostStockCount::class)($count, zeroUncounted: true),
    ))->toBe(['ok', 'ok'])
        ->and(Stock::onHand($milk, $wh))->toBe('0.000000')
        ->and($count->lines()->sole()->difference_quantity)->toBe('-6.000000');
});

it('does not hold up postings of other products while a count of units is posted', function () {
    $pen = Stock::variant(['name' => 'Pen']);
    $phone = Stock::serialVariant();
    [$wh, $other] = [Stock::location('WH1'), Stock::location('WH2')];
    Stock::receive($pen, $other, 5, '1');
    $serials = array_map(fn (int $i) => "S{$i}", range(1, 20));
    app(RegisterStockUnits::class)($phone, $serials);
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh)));

    foreach ($serials as $serial) {
        app(RecordCount::class)($count, new CountEntryData($phone, 1, unit: $serial));
    }

    app(CompleteStockCount::class)($count);
    $child = forkChild(function () use ($pen, $other) {
        DB::statement(DB::getDriverName() === 'mysql' ? 'set session innodb_lock_wait_timeout = 2' : "set lock_timeout = '2s'");
        DB::transaction(fn () => Stock::issue($pen, $other, 1));

        return 'issued';
    });

    DB::beginTransaction();
    app(PostStockCount::class)($count);
    ($child['go'])();
    $issued = ($child['wait'])(); // before our commit: it must not need our locks
    DB::commit();

    expect($issued)->toBe('issued')->and(Stock::onHand($phone, $wh))->toBe('20.000000');
});

it('waits for a count freezing any of its lines before locking variants', function () {
    [$pen, $phone] = [Stock::variant(['name' => 'Pen']), Stock::serialVariant()];
    $wh = Stock::location('WH1');
    [$a, $b] = [Stock::location('A', $wh), Stock::location('B', $wh)];
    Stock::receiveUnits($phone, $a, ['S1'], '1');
    Stock::receive($pen, $b, 5, '1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh)));
    app(RecordCount::class)($count, new CountEntryData($phone, 0, $a, unit: 'S1'));
    app(RecordCount::class)($count, new CountEntryData($pen, 3, $b));
    app(CompleteStockCount::class)($count);

    // Enough frozen counts elsewhere for the database to look up the right one by location.
    for ($i = 0; $i < 30; $i++) {
        app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData(Stock::location("X{$i}"), freezeLocation: true)));
    }

    $freezing = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($b, freezeLocation: true)));

    if (DB::getDriverName() === 'mysql') {
        DB::select('analyze table inv_stock_counts, inv_locations'); // with old statistics it locks every frozen count
    }

    [$recorded, $posted] = interleave(
        fn () => app(RecordCount::class)($freezing, new CountEntryData($pen, 5)),
        StockCount::class, 'retrieved', // the count is locked, the variant is not
        fn () => app(PostStockCount::class)($count),
    );

    expect($recorded)->toBe('ok')->and($posted)->toStartWith('refused: ')->toContain('frozen');
});

it('keeps a recount that repeats the figure of its older snapshot', function () {
    $pen = Stock::variant();
    $wh = Stock::location('WH1');
    Stock::receive($pen, $wh, 10, '1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh)));
    $record = fn (int $quantity) => app(RecordCount::class)($count, new CountEntryData($pen, $quantity));
    $record(5);
    $child = forkChild(fn () => $record(7)->counted_quantity);

    DB::beginTransaction();
    StockCountLine::query()->count(); // takes the snapshot
    ($child['go'])();
    expect(($child['wait'])())->toBe('7.000000');
    $record(5);
    DB::commit();

    expect($count->lines()->sole()->counted_quantity)->toBe('5.000000');
});

it('posts a document while another is created for the same variant, without a deadlock', function (string $document) {
    $pen = Stock::variant();
    [$a, $b] = [Stock::location('WH1'), Stock::location('WH2')];
    Stock::receive($pen, $a, 10, '1');

    [$create, $post, $line] = match ($document) {
        'transfer' => [fn () => app(CreateTransfer::class)(new TransferData($a, $b, [new TransferLineData($pen, 1)])), ShipTransfer::class, StockTransferLine::class],
        'adjustment' => [fn () => app(CreateAdjustment::class)(new AdjustmentData($a, [new AdjustmentLineData($pen, -1)])), PostAdjustment::class, StockAdjustmentLine::class],
    };

    // Both sides own their transactions and retry, so a deadlock only shows as a rollback.
    $rollbacks = 0;
    Event::listen(TransactionRolledBack::class, function () use (&$rollbacks): void {
        $rollbacks++;
    });
    $draft = $create();
    $child = forkChild(function () use ($create, &$rollbacks): string {
        $create();

        return "rollbacks: {$rollbacks}";
    });

    $paused = false;
    $line::retrieved(function () use ($child, &$paused): void {
        if (! $paused) {
            $paused = true;
            ($child['go'])();
            usleep(500_000); // our lines are read; let the other side lock the variant and insert its own
        }
    });
    app($post)($draft);

    expect(($child['wait'])())->toBe('rollbacks: 0')
        ->and($paused)->toBeTrue()->and($rollbacks)->toBe(0)
        ->and(Stock::onHand($pen, $a))->toBe('9.000000');
})->with(['transfer', 'adjustment']);

it('does not wait for the variant of a serial that was counted where it is', function () {
    [$phone, $pen] = [Stock::serialVariant(), Stock::variant(['name' => 'Pen'])];
    $wh = Stock::location('WH1');
    Stock::receiveUnits($phone, $wh, ['S1'], '1');
    Stock::receive($pen, $wh, 5, '1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh)));
    app(RecordCount::class)($count, new CountEntryData($phone, 1, unit: 'S1'));
    app(RecordCount::class)($count, new CountEntryData($pen, 4));
    app(CompleteStockCount::class)($count);
    $child = forkChild(function () use ($count) {
        DB::statement(DB::getDriverName() === 'mysql' ? 'set session innodb_lock_wait_timeout = 2' : "set lock_timeout = '2s'");
        app(PostStockCount::class)($count);

        return 'posted';
    });

    DB::beginTransaction();
    Variant::query()->whereKey($phone->id)->lockForUpdate()->first();
    ($child['go'])();
    $posted = ($child['wait'])();
    DB::commit();

    expect($posted)->toBe('posted')->and(Stock::onHand($pen, $wh))->toBe('4.000000')
        ->and($count->lines()->where('variant_id', $phone->id)->sole()->difference_quantity)->toBe('0.000000');
});

it('replays a quick adjustment committed after the snapshot of the caller\'s transaction', function () {
    $pen = Stock::variant();
    $wh = Stock::location('WH1');
    $adjust = fn () => app(AdjustStock::class)($pen, $wh, 5, options: new PostingOptions(idempotencyKey: 'k1'))->id;
    $child = forkChild($adjust);

    DB::beginTransaction();
    StockMovement::query()->count(); // takes the snapshot
    ($child['go'])();
    $first = ($child['wait'])();
    $again = $adjust();
    DB::commit();

    expect((string) $again)->toBe($first)->and(Stock::onHand($pen, $wh))->toBe('5.000000');
});

it('ships, receives and settles a transfer in a transaction older than its last step', function (string $step) {
    config(['inventory.transfers.two_step' => $step !== 'ship in one step']);
    $pen = Stock::variant();
    [$a, $b] = [Stock::location('WH1'), Stock::location('WH2')];
    Stock::receive($pen, $a, 10, '1.5');
    $create = fn () => app(CreateTransfer::class)(new TransferData($a, $b, [new TransferLineData($pen, 4)]));
    $ship = fn (StockTransfer $transfer) => app(ShipTransfer::class)($transfer, new PostingOptions(idempotencyKey: 'ship'));
    $receive = fn (StockTransfer $transfer, int $quantity) => app(ReceiveTransfer::class)($transfer, [$transfer->lines()->sharedLock()->sole()->id => $quantity]);

    [$before, $now] = match ($step) {
        'ship in one step' => [$create, $ship],
        'ship again' => [fn () => $ship($create()), $ship],
        'receive' => [fn () => $ship($create()), fn (StockTransfer $transfer) => $receive($transfer, 4)],
        'resolve' => [fn () => $receive($ship($create()), 3), fn (StockTransfer $transfer) => app(ResolveTransferDiscrepancy::class)($transfer, TransferResolution::Return)],
    };
    $child = forkChild(fn () => $before()->id);

    DB::beginTransaction();
    StockMovement::query()->count(); // takes the snapshot
    ($child['go'])();
    $id = ($child['wait'])();
    expect($id)->toBeNumeric(); // or the error of the other process
    $now(StockTransfer::query()->whereKey($id)->sharedLock()->sole());
    DB::commit();

    $line = StockTransferLine::query()->sole();
    [$status, $received, $resolved, $atA, $atB] = match ($step) {
        'ship in one step', 'receive' => [TransferStatus::Received, '4.000000', '0.000000', '6.000000', '4.000000'],
        'ship again' => [TransferStatus::InTransit, '0.000000', '0.000000', '6.000000', '0.000000'],
        'resolve' => [TransferStatus::Received, '3.000000', '1.000000', '7.000000', '3.000000'],
    };

    expect($line->transfer->status)->toBe($status)
        ->and($line->quantity_received)->toBe($received)->and($line->quantity_resolved)->toBe($resolved)
        ->and(Stock::onHand($pen, $a))->toBe($atA)->and(Stock::onHand($pen, $b))->toBe($atB);
})->with(['ship in one step', 'ship again', 'receive', 'resolve']);

it('does not hold up other postings while a transfer is received', function () {
    [$pen, $cup] = [Stock::variant(['name' => 'Pen']), Stock::variant(['name' => 'Cup'])];
    [$a, $b] = [Stock::location('WH1'), Stock::location('WH2')];
    Stock::receive($pen, $a, 10, '1');
    $transfer = app(ShipTransfer::class)(app(CreateTransfer::class)(new TransferData($a, $b, [new TransferLineData($pen, 4)])));
    $child = forkChild(function () use ($cup, $a) {
        DB::statement(DB::getDriverName() === 'mysql' ? 'set session innodb_lock_wait_timeout = 2' : "set lock_timeout = '2s'");
        Stock::receive($cup, $a, 1, '1');

        return 'posted';
    });

    // Paused with the ship costs read, before the movements of this leg are inserted.
    $posted = null;
    StockMovementBatch::creating(function () use ($child, &$posted): void {
        if ($posted === null) {
            ($child['go'])();
            $posted = ($child['wait'])();
        }
    });
    DB::transaction(fn () => app(ReceiveTransfer::class)($transfer));

    expect($posted)->toBe('posted')->and(Stock::onHand($pen, $b))->toBe('4.000000');
});

it('retries a count or transfer step that a deadlock rolled back', function (string $step) {
    $pen = Stock::variant();
    [$a, $b] = [Stock::location('WH1'), Stock::location('WH2')];
    Stock::receive($pen, $a, 10, '1');
    $count = app(CreateStockCount::class)(new StockCountData($a));
    $shipped = fn () => app(ShipTransfer::class)(app(CreateTransfer::class)(new TransferData($a, $b, [new TransferLineData($pen, 4)])));

    [$run, $model] = match ($step) {
        'start' => [fn () => app(StartStockCount::class)($count), StockCount::class],
        'complete' => [(function () use ($count) {
            app(StartStockCount::class)($count);

            return fn () => app(CompleteStockCount::class)($count);
        })(), StockCount::class],
        'cancel' => [fn () => app(CancelStockCount::class)($count), StockCount::class],
        'receive' => [(function () use ($shipped) {
            $transfer = $shipped();

            return fn () => app(ReceiveTransfer::class)($transfer);
        })(), StockTransfer::class],
        'resolve' => [(function () use ($shipped) {
            $transfer = $shipped();
            app(ReceiveTransfer::class)($transfer, []);

            return fn () => app(ResolveTransferDiscrepancy::class)($transfer, TransferResolution::Return);
        })(), StockTransfer::class],
        'adjust' => [fn () => app(AdjustStock::class)($pen, $a, -4), StockAdjustment::class],
    };

    $batches = StockMovementBatch::query()->count();
    $failures = 0;
    $model::updated(function () use (&$failures): void {
        if ($failures++ === 0) {
            throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
        }
    });

    $status = $run()->status;

    expect($failures)->toBe(2)->and($status->value)->toBe(match ($step) {
        'start' => 'counting', 'complete' => 'review', 'cancel' => 'cancelled', 'adjust' => 'posted', default => 'received',
    });
    [$posted, $atA, $atB] = match ($step) {
        'receive' => [1, '6.000000', '4.000000'],
        'adjust' => [1, '6.000000', '0.000000'],
        'resolve' => [1, '10.000000', '0.000000'],
        default => [0, '10.000000', '0.000000'],
    };
    expect(StockMovementBatch::query()->count() - $batches)->toBe($posted)
        ->and(Stock::onHand($pen, $a))->toBe($atA)->and(Stock::onHand($pen, $b))->toBe($atB);
})->with(['start', 'complete', 'cancel', 'receive', 'resolve', 'adjust']);

it('ends a freezing count while a posting checks for frozen counts, without a deadlock', function (string $action) {
    $pen = Stock::variant();
    $wh = Stock::location('WH1');
    Stock::receive($pen, $wh, 10, '1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh, freezeLocation: true)));

    $rollbacks = 0;
    Event::listen(TransactionRolledBack::class, function () use (&$rollbacks): void {
        $rollbacks++;
    });

    // The posting's freeze check holds the index entry while it waits for the row: stop it between the two.
    $index = Inventory::index('stock_counts', 'status_freeze_location_index');
    $child = forkChild(function () use ($count, $action, &$rollbacks): string {
        app($action)($count);

        return "rollbacks: {$rollbacks}";
    });
    DB::beginTransaction();
    DB::select('select id from '.Inventory::table('stock_counts')." force index ({$index}) where status = 'counting' and freeze_location = 1 for share"); // covered: locks the index only
    ($child['go'])();
    waitForLockWait(); // the other side wants the index entry
    StockCount::query()->whereKey($count->id)->sharedLock()->sole();
    DB::commit();

    expect(($child['wait'])())->toBe('rollbacks: 0')->and($rollbacks)->toBe(0)
        ->and($count->refresh()->status)->not->toBe(StockCountStatus::Counting);
})->with([CompleteStockCount::class, CancelStockCount::class])
    ->skip(fn () => DB::connection()->getDriverName() !== 'mysql', 'Only MySQL locks index entries.');

it('cancels a freezing count while a posting waits for it, and the posting retries', function () {
    $pen = Stock::variant();
    $wh = Stock::location('WH1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh, freezeLocation: true)));

    $rollbacks = 0;
    Event::listen(TransactionRolledBack::class, function () use (&$rollbacks): void {
        $rollbacks++;
    });
    $child = forkChild(function () use ($pen, $wh): string {
        Stock::receive($pen, $wh, 5, '1');

        return 'posted';
    });
    StockCount::updating(function () use ($child): void {
        ($child['go'])();
        waitForLockWait(); // the posting's freeze check wants the count we locked
    });
    app(CancelStockCount::class)($count);

    expect(($child['wait'])())->toBe('posted')->and($rollbacks)->toBe(0)
        ->and($count->refresh()->status)->toBe(StockCountStatus::Cancelled)
        ->and(Stock::onHand($pen, $wh))->toBe('5.000000');
})->skip(fn () => DB::connection()->getDriverName() !== 'mysql', 'Only MySQL locks index entries.');

it('completes and posts a freezing count whatever the table prefixes', function (string $connection, string $table) {
    config(['database.connections.'.DB::getDefaultConnection().'.prefix' => $connection, 'inventory.table_prefix' => $table]);
    DB::purge();
    $this->artisan('migrate:fresh')->assertSuccessful();
    $this->seed([SystemLocationsSeeder::class, UnitsSeeder::class]);
    $pen = Stock::variant();
    $wh = Stock::location('WH1');
    Stock::receive($pen, $wh, 10, '1');
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData($wh, freezeLocation: true)));
    app(RecordCount::class)($count, new CountEntryData($pen, 8));
    app(CompleteStockCount::class)($count);
    DB::transaction(fn () => app(PostStockCount::class)($count)); // reads the lines through a named index too

    expect(Stock::onHand($pen, $wh))->toBe('8.000000');
})->with([['app_', 'inv_'], ['', 'inv-'], ['', 'INV_']]);
