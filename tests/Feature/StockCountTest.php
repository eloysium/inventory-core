<?php

use Illuminate\Database\Eloquent\Model;
use Eloysium\Inventory\Actions\Documents\CancelStockCount;
use Eloysium\Inventory\Actions\Documents\CompleteStockCount;
use Eloysium\Inventory\Actions\Documents\CreateStockCount;
use Eloysium\Inventory\Actions\Documents\PostStockCount;
use Eloysium\Inventory\Actions\Documents\RecordCount;
use Eloysium\Inventory\Actions\Documents\StartStockCount;
use Eloysium\Inventory\Actions\Stock\ReverseMovementBatch;
use Eloysium\Inventory\Data\CountEntryData;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Data\StockCountData;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\StockCountStatus;
use Eloysium\Inventory\Events\StockCountPosted;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Tests\Fixtures\Stock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 09:00:00');
    $this->a = Stock::variant();
    $this->b = Stock::variant(['name' => 'Gadget']);
    $this->wh = Stock::location('WH1');
    $this->binA = Stock::location('A', $this->wh, LocationType::Bin);
    $this->binB = Stock::location('B', $this->wh, LocationType::Bin);
    $this->wh2 = Stock::location('WH2');
    Stock::receive($this->a, $this->binA, 10, '4');
    Stock::receive($this->b, $this->binB, 5, '2');
});

afterEach(fn () => Carbon::setTestNow());

function later(string $time): void
{
    Carbon::setTestNow('2026-12-22 '.$time);
}

function countOf($test, array $data = []): StockCount
{
    return app(CreateStockCount::class)(new StockCountData(...array_merge(['location' => $test->wh], $data)));
}

function record(StockCount $count, $variant, $qty, $location = null, ?string $reason = null)
{
    return app(RecordCount::class)($count, new CountEntryData($variant, $qty, $location, reason: $reason));
}

it('counts a subtree, posts only the differences and stores the variance', function () {
    Event::fake([StockCountPosted::class]);
    $c = Stock::variant(['name' => 'Found']);

    $count = countOf($this);
    expect($count->number)->toBe('CNT-000001')->and($count->lines)->toHaveCount(2);

    later('09:10:00');
    app(StartStockCount::class)($count);
    record($count, $this->a, 8, $this->binA, 'damaged');
    record($count, $this->b, 5, $this->binB);
    record($count, $c, 3, $this->binA); // found stock gets its own line
    app(CompleteStockCount::class)($count);
    app(PostStockCount::class)($count);

    expect($count->status)->toBe(StockCountStatus::Posted)
        ->and(Stock::onHand($this->a, $this->binA))->toBe('8.000000')
        ->and(Stock::onHand($this->b, $this->binB))->toBe('5.000000')
        ->and(Stock::onHand($c, $this->binA))->toBe('3.000000');

    $line = $count->lines()->where('variant_id', $this->a->id)->first();
    expect($line->system_quantity)->toBe('10.000000')
        ->and($line->difference_quantity)->toBe('-2.000000')
        ->and($line->difference_cost)->toBe('-8.000000');

    $matched = $count->lines()->where('variant_id', $this->b->id)->first();
    expect($matched->difference_quantity)->toBe('0.000000')->and($matched->difference_cost)->toBe('0.000000');

    $movements = StockMovement::query()->where('batch_id', $count->batch_id)->get();
    expect($movements)->toHaveCount(2)
        ->and($movements->pluck('type')->unique()->all())->toBe([MovementType::Count])
        ->and($movements->firstWhere('variant_id', $this->a->id)->reason)->toBe('damaged')
        ->and($movements->firstWhere('variant_id', $this->a->id)->source->is($line))->toBeTrue();

    Event::assertDispatched(StockCountPosted::class);
});

it('measures each line against stock as it stood when it was counted', function () {
    $count = countOf($this);
    later('09:10:00');
    app(StartStockCount::class)($count);

    later('09:20:00');
    Stock::issue($this->a, $this->binA, 3); // before counting: the count should see 7
    later('09:30:00');
    record($count, $this->a, 7, $this->binA);
    record($count, $this->b, 5, $this->binB);
    later('09:40:00');
    Stock::issue($this->b, $this->binB, 2); // after counting: must not look like a loss

    later('09:50:00');
    app(CompleteStockCount::class)($count);
    app(PostStockCount::class)($count);

    expect($count->batch_id)->toBeNull() // nothing to correct
        ->and(Stock::onHand($this->a, $this->binA))->toBe('7.000000')
        ->and(Stock::onHand($this->b, $this->binB))->toBe('3.000000');
});

it('separates movements in the same second as the count exactly', function () {
    $count = countOf($this);
    app(StartStockCount::class)($count);

    // All in one frozen second: an issue just before counting, then one just after.
    Stock::issue($this->a, $this->binA, 2);
    record($count, $this->a, 8, $this->binA);
    Stock::issue($this->a, $this->binA, 3);

    app(CompleteStockCount::class)($count);
    app(PostStockCount::class)($count);

    $line = $count->lines()->where('variant_id', $this->a->id)->first();
    expect($line->system_quantity)->toBe('8.000000')
        ->and($line->difference_quantity)->toBe('0.000000')
        ->and(Stock::onHand($this->a, $this->binA))->toBe('5.000000');
});

it('freezes the counted subtree while counting when asked', function () {
    $count = countOf($this, ['freezeLocation' => true]);
    app(StartStockCount::class)($count);

    expect(fn () => Stock::receive($this->a, $this->binA, 1, '4'))->toThrow(InvalidMovement::class);
    expect(fn () => Stock::issue($this->b, $this->binB, 1))->toThrow(InvalidMovement::class);
    Stock::receive($this->a, $this->wh2, 1, '4'); // outside the subtree

    app(CompleteStockCount::class)($count);
    Stock::receive($this->a, $this->binA, 1, '4');

    expect(Stock::onHand($this->a, $this->binA))->toBe('11.000000');
});

it('leaves uncounted lines alone unless told to count them as zero', function () {
    $count = countOf($this);
    app(StartStockCount::class)($count);
    record($count, $this->a, 10, $this->binA);
    app(CompleteStockCount::class)($count);
    app(PostStockCount::class)($count);
    expect(Stock::onHand($this->b, $this->binB))->toBe('5.000000');

    $zeroed = countOf($this);
    app(StartStockCount::class)($zeroed);
    record($zeroed, $this->a, 10, $this->binA);
    app(CompleteStockCount::class)($zeroed);
    later('09:30:00');
    app(PostStockCount::class)($zeroed, zeroUncounted: true);

    $line = $zeroed->lines()->where('variant_id', $this->b->id)->first();
    expect(Stock::onHand($this->b, $this->binB))->toBe('0.000000')
        ->and($line->counted_quantity)->toBe('0.000000')
        ->and($line->difference_quantity)->toBe('-5.000000');
});

it('enforces the count life cycle and subtree', function () {
    $count = countOf($this);

    expect(fn () => record($count, $this->a, 1))->toThrow(DocumentStateInvalid::class);
    app(StartStockCount::class)($count);
    expect(fn () => record($count, $this->a, 1, $this->wh2))->toThrow(InvalidLocation::class);
    expect(fn () => app(PostStockCount::class)($count))->toThrow(DocumentStateInvalid::class);

    app(CancelStockCount::class)($count);
    expect($count->status)->toBe(StockCountStatus::Cancelled)
        ->and(fn () => app(StartStockCount::class)($count))->toThrow(DocumentStateInvalid::class);
});

it('limits a cycle count to the given variants', function () {
    $count = countOf($this, ['variants' => [$this->b]]);

    expect($count->lines->pluck('variant_id')->all())->toBe([$this->b->id]);
});

it('reverses a posted count and retries a posting safely', function () {
    $count = countOf($this);
    app(StartStockCount::class)($count);
    record($count, $this->a, 6, $this->binA);
    app(CompleteStockCount::class)($count);

    $options = new PostingOptions(idempotencyKey: 'count-1');
    app(PostStockCount::class)($count, options: $options);
    app(PostStockCount::class)(StockCount::query()->find($count->id), options: $options);
    expect(Stock::onHand($this->a, $this->binA))->toBe('6.000000');

    app(ReverseMovementBatch::class)($count->fresh()->batch);

    expect($count->fresh()->status)->toBe(StockCountStatus::Reversed)
        ->and(Stock::onHand($this->a, $this->binA))->toBe('10.000000');
});

it('requires the stock_counts feature', function () {
    config(['inventory.features.stock_counts' => false]);

    expect(fn () => countOf($this))->toThrow(DocumentStateInvalid::class);
});

it('replays a retried posting of a count with no differences', function () {
    $count = countOf($this);
    app(StartStockCount::class)($count);
    record($count, $this->a, 10, $this->binA);
    app(CompleteStockCount::class)($count);

    $options = new PostingOptions(idempotencyKey: 'count-zero');
    app(PostStockCount::class)($count, options: $options);
    $again = app(PostStockCount::class)(StockCount::query()->find($count->id), options: $options);

    expect($again->status)->toBe(StockCountStatus::Posted)->and($again->batch_id)->toBeNull();
    expect(fn () => app(PostStockCount::class)(StockCount::query()->find($count->id)))->toThrow(DocumentStateInvalid::class);
});

it('completes a count loaded without its other columns', function () {
    $count = app(StartStockCount::class)(app(CreateStockCount::class)(new StockCountData(Stock::location('WH9'), freezeLocation: true)));
    Model::preventAccessingMissingAttributes();

    try {
        app(CompleteStockCount::class)(StockCount::query()->select('id')->findOrFail($count->id));
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }

    expect($count->refresh()->status)->toBe(StockCountStatus::Review);
});
