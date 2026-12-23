<?php

use Eloysium\Inventory\Actions\Documents\CancelAdjustment;
use Eloysium\Inventory\Actions\Documents\CreateAdjustment;
use Eloysium\Inventory\Actions\Documents\PostAdjustment;
use Eloysium\Inventory\Actions\Stock\AdjustStock;
use Eloysium\Inventory\Actions\Stock\ReverseMovementBatch;
use Eloysium\Inventory\Data\AdjustmentData;
use Eloysium\Inventory\Data\AdjustmentLineData;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Enums\DocumentStatus;
use Eloysium\Inventory\Exceptions\DocumentStateInvalid;
use Eloysium\Inventory\Exceptions\IdempotencyKeyConflict;
use Eloysium\Inventory\Exceptions\InsufficientStock;
use Eloysium\Inventory\Exceptions\MovementAlreadyReversed;
use Eloysium\Inventory\Models\StockAdjustment;
use Eloysium\Inventory\Models\StockMovementBatch;
use Eloysium\Inventory\Tests\Fixtures\Stock;

beforeEach(function () {
    $this->a = Stock::variant();
    $this->b = Stock::variant(['name' => 'Gadget']);
    $this->wh = Stock::location('WH1');
    Stock::receive($this->b, $this->wh, 5, '3');
});

function draft($test)
{
    return app(CreateAdjustment::class)(new AdjustmentData($test->wh, [
        new AdjustmentLineData($test->a, '4', '2'),
        new AdjustmentLineData($test->b, '-2'),
    ], 'correction'));
}

it('creates numbered drafts and posts them', function () {
    $adj = draft($this);
    expect($adj->number)->toBe('ADJ-000001')->and($adj->status)->toBe(DocumentStatus::Draft);

    app(PostAdjustment::class)($adj);

    expect($adj->status)->toBe(DocumentStatus::Posted)
        ->and($adj->batch->source_id)->toBe($adj->id)
        ->and(Stock::onHand($this->a, $this->wh))->toBe('4.000000')
        ->and(Stock::onHand($this->b, $this->wh))->toBe('3.000000')
        ->and($adj->batch->movements->firstWhere('variant_id', $this->a->id)->total_cost)->toBe('8.000000');
});

it('posts a document only once', function () {
    $adj = draft($this);
    app(PostAdjustment::class)($adj);

    app(PostAdjustment::class)($adj->fresh());
})->throws(DocumentStateInvalid::class);

it('cancels drafts only', function () {
    $adj = app(CancelAdjustment::class)(draft($this));
    expect($adj->status)->toBe(DocumentStatus::Cancelled);

    app(PostAdjustment::class)($adj);
})->throws(DocumentStateInvalid::class);

it('reverses a posted adjustment once', function () {
    $adj = app(PostAdjustment::class)(draft($this));

    app(ReverseMovementBatch::class)($adj->batch, 'entered twice');

    expect($adj->fresh()->status)->toBe(DocumentStatus::Reversed)
        ->and(Stock::onHand($this->a, $this->wh))->toBe('0.000000')
        ->and(Stock::onHand($this->b, $this->wh))->toBe('5.000000')
        ->and(fn () => app(ReverseMovementBatch::class)($adj->batch))->toThrow(MovementAlreadyReversed::class)
        ->and(fn () => app(ReverseMovementBatch::class)($adj->fresh()->batch->reversal))->toThrow(MovementAlreadyReversed::class);
});

it('does a quick one-line adjustment', function () {
    $adj = app(AdjustStock::class)($this->a, $this->wh, '7', 'found');

    expect($adj->status)->toBe(DocumentStatus::Posted)
        ->and(Stock::onHand($this->a, $this->wh))->toBe('7.000000');
});

it('cannot reverse a receipt whose stock is gone', function () {
    $receipt = Stock::receive($this->a, $this->wh, 2);
    Stock::issue($this->a, $this->wh, 2);

    app(ReverseMovementBatch::class)($receipt->batch);
})->throws(InsufficientStock::class);

it('returns the first adjustment when AdjustStock is retried with the same key', function () {
    $options = new PostingOptions(idempotencyKey: 'adj-1');

    $first = app(AdjustStock::class)($this->a, $this->wh, '3', 'found', '2', $options);
    $again = app(AdjustStock::class)($this->a, $this->wh, '3', 'found', '2', $options);

    expect($again->id)->toBe($first->id)
        ->and(StockAdjustment::query()->count())->toBe(1)
        ->and(Stock::onHand($this->a, $this->wh))->toBe('3.000000');
});

it('refuses an AdjustStock retry whose request differs', function () {
    $options = new PostingOptions(idempotencyKey: 'adj-1');
    app(AdjustStock::class)($this->a, $this->wh, '3', 'found', null, $options);

    expect(fn () => app(AdjustStock::class)($this->a, $this->wh, '4', 'found', null, $options))
        ->toThrow(IdempotencyKeyConflict::class);
    expect(StockAdjustment::query()->count())->toBe(1);
});

it('returns a posted adjustment when its posting is retried with the same key', function () {
    $adj = draft($this);
    $options = new PostingOptions(idempotencyKey: 'post-1');
    app(PostAdjustment::class)($adj, $options);

    $again = app(PostAdjustment::class)(StockAdjustment::query()->find($adj->id), $options);

    expect($again->status)->toBe(DocumentStatus::Posted)
        ->and(StockMovementBatch::query()->where('idempotency_key', 'post-1')->count())->toBe(1)
        ->and(Stock::onHand($this->a, $this->wh))->toBe('4.000000');

    expect(fn () => app(PostAdjustment::class)($adj, new PostingOptions(idempotencyKey: 'post-2')))
        ->toThrow(DocumentStateInvalid::class);
    expect(fn () => app(PostAdjustment::class)($adj, new PostingOptions(idempotencyKey: 'post-1', reason: 'other')))
        ->toThrow(IdempotencyKeyConflict::class);
});

it('rechecks the stored status before cancelling', function () {
    $adj = draft($this);
    $stale = StockAdjustment::query()->find($adj->id);
    app(PostAdjustment::class)($adj);

    expect(fn () => app(CancelAdjustment::class)($stale))->toThrow(DocumentStateInvalid::class);
    expect($adj->fresh()->status)->toBe(DocumentStatus::Posted);
});

it('points each movement at its document line and the batch at the document', function () {
    $adj = app(PostAdjustment::class)(draft($this));
    $lines = $adj->lines()->orderBy('id')->get();
    $movements = $adj->batch->movements()->orderBy('id')->get();

    expect($adj->batch->source->is($adj))->toBeTrue()
        ->and($movements[0]->source->is($lines[0]))->toBeTrue()
        ->and($movements[1]->source->is($lines[1]))->toBeTrue();

    $reversal = app(ReverseMovementBatch::class)($adj->batch);

    expect($reversal->batch->source->is($adj))->toBeTrue()
        ->and($reversal->movements)->toHaveCount($movements->count());

    foreach ($reversal->movements as $movement) {
        expect($movement->source_id)->toBe($movements->firstWhere('id', $movement->reverses_id)->source_id);
    }
});
