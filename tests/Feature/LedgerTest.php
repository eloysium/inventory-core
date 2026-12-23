<?php

use Eloysium\Inventory\Actions\Catalog\ArchiveLocation;
use Eloysium\Inventory\Actions\Catalog\ArchiveProduct;
use Eloysium\Inventory\Actions\Catalog\ChangeTrackingType;
use Eloysium\Inventory\Actions\Catalog\UpdateLocation;
use Eloysium\Inventory\Actions\Documents\CreateAdjustment;
use Eloysium\Inventory\Actions\Documents\PostAdjustment;
use Eloysium\Inventory\Actions\Stock\ReverseMovementBatch;
use Eloysium\Inventory\Actions\Stock\ScrapStock;
use Eloysium\Inventory\Contracts\MovementGuard;
use Eloysium\Inventory\Data\AdjustmentData;
use Eloysium\Inventory\Data\AdjustmentLineData;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Data\StockMoveData;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\MovementType;
use Eloysium\Inventory\Enums\ProductType;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Events\StockMoved;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Exceptions\ImmutableRecord;
use Eloysium\Inventory\Exceptions\InsufficientStock;
use Eloysium\Inventory\Exceptions\InvalidConfiguration;
use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Exceptions\TrackingTypeLocked;
use Eloysium\Inventory\Ledger\MovementBatch;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Tests\Fixtures\Stock;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->variant = Stock::variant();
    $this->wh = Stock::location('WH1');
    $this->binA = Stock::location('A', $this->wh, LocationType::Bin);
    $this->binB = Stock::location('B', $this->wh, LocationType::Bin);
});

it('receives stock as a double-entry movement from Suppliers', function () {
    $posted = Stock::receive($this->variant, $this->binA, 10, '5');
    $m = $posted->movements->first();

    expect($m->from_location_id)->toBe(Location::system(LocationUsage::Supplier)->id)
        ->and($m->to_location_id)->toBe($this->binA->id)
        ->and($m->quantity)->toBe('10.000000')
        ->and($m->total_cost)->toBe('50.000000')
        ->and($posted->batch->type->value)->toBe('receipt')
        ->and(Stock::onHand($this->variant, $this->binA))->toBe('10.000000');
});

it('issues, transfers and scraps', function () {
    Stock::receive($this->variant, $this->binA, 10, '5');
    Stock::transfer($this->variant, $this->binA, $this->binB, 4);
    Stock::issue($this->variant, $this->binB, 1);
    app(ScrapStock::class)(new StockMoveData($this->variant, $this->binA, 2, options: new PostingOptions(reason: 'damaged')));

    expect(Stock::onHand($this->variant, $this->binA))->toBe('4.000000')
        ->and(Stock::onHand($this->variant, $this->binB))->toBe('3.000000')
        ->and(Stock::onHand($this->variant, $this->wh, descendants: true))->toBe('7.000000')
        ->and(Stock::onHand($this->variant))->toBe('7.000000');
});

it('refuses negative stock and writes nothing', function () {
    Stock::receive($this->variant, $this->binA, 3);

    expect(fn () => Stock::issue($this->variant, $this->binA, 4))->toThrow(InsufficientStock::class)
        ->and(StockMovement::query()->count())->toBe(1)
        ->and(Stock::onHand($this->variant, $this->binA))->toBe('3.000000');
});

it('allows negative stock when configured', function () {
    config(['inventory.stock.allow_negative' => true]);

    Stock::issue($this->variant, $this->binA, 2);

    expect(Stock::onHand($this->variant, $this->binA))->toBe('-2.000000');
});

it('rejects products that cannot move', function (array $product) {
    config(['inventory.features.lots' => true, 'inventory.features.serials' => true]);

    Stock::receive(Stock::variant($product), $this->binA, 1);
})->with([
    'service' => [['type' => ProductType::Service]],
    'consumable' => [['type' => ProductType::Consumable]],
    'inactive' => [['isActive' => false]],
    'batch (lots arrive in M4)' => [['trackingType' => TrackingType::Batch]],
    'serial (serials arrive in M4)' => [['trackingType' => TrackingType::Serial]],
])->throws(InvalidMovement::class);

it('rejects archived products', function () {
    app(ArchiveProduct::class)($this->variant->product);

    Stock::receive($this->variant->fresh(), $this->binA, 1);
})->throws(InvalidMovement::class);

it('enforces base unit precision', function () {
    Stock::receive($this->variant, $this->binA, '0.5');
})->throws(InvalidQuantity::class);

it('rejects bad locations', function (string $case) {
    match ($case) {
        'same' => Stock::transfer($this->variant, $this->binA, $this->binA, 1),
        'virtual target' => Stock::receive($this->variant, Location::system(LocationUsage::Scrap), 1),
        'not stockable' => Stock::receive($this->variant, tap($this->binA)->update(['is_stockable' => false]), 1),
    };
})->with(['same', 'virtual target', 'not stockable'])->throws(InvalidMovement::class);

it('controls backdating, lock dates and future dates', function () {
    $past = new PostingOptions(occurredAt: now()->subDay());

    expect(fn () => Stock::receive($this->variant, $this->binA, 1, o: $past))->toThrow(InvalidMovement::class);

    config(['inventory.stock.allow_backdating' => true]);
    expect(Stock::receive($this->variant, $this->binA, 1, o: $past)->movements->first()->occurred_at->isYesterday())->toBeTrue();

    config(['inventory.stock.lock_date' => now()->subDay()->toDateString()]);
    expect(fn () => Stock::receive($this->variant, $this->binA, 1, o: $past))->toThrow(InvalidMovement::class)
        ->and(fn () => Stock::receive($this->variant, $this->binA, 1, o: new PostingOptions(occurredAt: now()->addHour())))->toThrow(InvalidMovement::class);
});

it('replays a repeated request with the same idempotency key', function () {
    $first = Stock::receive($this->variant, $this->binA, 5, o: new PostingOptions(idempotencyKey: 'req-1'));
    $again = Stock::receive($this->variant, $this->binA, 5, o: new PostingOptions(idempotencyKey: 'req-1'));

    expect($again->replayed)->toBeTrue()
        ->and($again->batch->id)->toBe($first->batch->id)
        ->and(Stock::onHand($this->variant, $this->binA))->toBe('5.000000');

    Stock::receive($this->variant, $this->binA, 6, o: new PostingOptions(idempotencyKey: 'req-1'));
})->throws(IdempotencyKeyConflict::class);

it('keeps the ledger append-only', function (string $op) {
    $m = Stock::receive($this->variant, $this->binA, 1)->movements->first();

    $op === 'update' ? $m->update(['quantity' => '2']) : $m->delete();
})->with(['update', 'delete'])->throws(ImmutableRecord::class);

it('dispatches StockMoved only for committed postings', function () {
    Event::fake([StockMoved::class]);

    Stock::receive($this->variant, $this->binA, 1);
    try {
        Stock::issue($this->variant, $this->binA, 5);
    } catch (InsufficientStock) {
    }

    Event::assertDispatchedTimes(StockMoved::class, 1);
});

it('blocks archiving a location that holds stock', function () {
    Stock::receive($this->variant, $this->binA, 1);

    app(ArchiveLocation::class)($this->binA);
})->throws(InvalidLocation::class);

it('rechecks the destination under lock, so a stale location cannot receive', function () {
    $stale = Stock::location('WH9');
    app(ArchiveLocation::class)($stale->fresh());

    expect(fn () => Stock::receive($this->variant, $stale, 1, '1'))->toThrow(InvalidMovement::class);
    expect(StockMovement::query()->count())->toBe(0);
});

it('lets tagged movement guards veto a posting', function () {
    app()->bind('test.guard', fn () => new class implements MovementGuard
    {
        public function check(MovementBatch $batch): void
        {
            if ($batch->type === MovementType::Issue) {
                throw InvalidMovement::emptyBatch();
            }
        }
    });
    app()->tag(['test.guard'], MovementGuard::TAG);

    Stock::receive($this->variant, $this->binA, 5, '1');

    expect(fn () => Stock::issue($this->variant, $this->binA, 1))->toThrow(InvalidMovement::class);
    expect(StockMovement::query()->count())->toBe(1);
});

it('refuses a tagged guard that does not implement the contract', function () {
    app()->bind('test.bad_guard', fn () => new stdClass);
    app()->tag(['test.bad_guard'], MovementGuard::TAG);

    expect(fn () => Stock::receive($this->variant, $this->binA, 1, '1'))->toThrow(InvalidConfiguration::class);
});

it('locks the tracking type once stock has moved', function () {
    config(['inventory.features.lots' => true]);
    $other = Stock::variant(['name' => 'Fresh']);
    expect(app(ChangeTrackingType::class)($other->product, TrackingType::Batch)->tracking_type)->toBe(TrackingType::Batch);

    Stock::receive($this->variant, $this->binA, 1);
    app(ChangeTrackingType::class)($this->variant->product, TrackingType::Batch);
})->throws(TrackingTypeLocked::class);

it('keeps balances when locations are re-coded', function () {
    Stock::receive($this->variant, $this->binA, 2);
    app(UpdateLocation::class)($this->wh, ['code' => 'MAIN']);

    expect(Stock::onHand($this->variant, $this->wh->fresh(), descendants: true))->toBe('2.000000')
        ->and(StockMovementBatch::query()->count())->toBe(1);
});

it('reverses the lines of a batch last to first', function () {
    $adjustment = app(CreateAdjustment::class)(new AdjustmentData($this->binA, [
        new AdjustmentLineData($this->variant, 5, '2'),
        new AdjustmentLineData($this->variant, -3),
    ]));
    app(PostAdjustment::class)($adjustment);
    $batch = StockMovementBatch::query()->findOrFail($adjustment->batch_id);
    $original = $batch->movements()->orderBy('id')->pluck('id')->all();

    $reversal = app(ReverseMovementBatch::class)($batch);

    expect($reversal->movements->pluck('reverses_id')->all())->toBe(array_reverse($original))
        ->and(Stock::onHand($this->variant, $this->binA))->toBe('0.000000');
});
