<?php

use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Database\Seeders\SystemLocationsSeeder;
use Eloysium\Inventory\Database\Seeders\UnitsSeeder;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Exceptions\InsufficientStock;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Tests\Fixtures\Stock;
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
