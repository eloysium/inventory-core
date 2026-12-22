<?php

use Eloysium\Inventory\Actions\Stock\ReverseMovementBatch;
use Eloysium\Inventory\Contracts\CostingMethod;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Exceptions\InvalidConfiguration;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Tests\Fixtures\Stock;

beforeEach(function () {
    $this->variant = Stock::variant();
    $this->wh1 = Stock::location('WH1');
    $this->wh2 = Stock::location('WH2');
});

it('keeps a moving weighted average', function () {
    Stock::receive($this->variant, $this->wh1, 10, '5');
    Stock::receive($this->variant, $this->wh1, 10, '7');
    expect($this->variant->fresh()->average_cost)->toBe('6.000000');

    $issue = Stock::issue($this->variant, $this->wh1, 5)->movements->first();
    expect($issue->total_cost)->toBe('30.000000')
        ->and($issue->unit_cost)->toBe('6.000000')
        ->and($this->variant->fresh()->average_cost)->toBe('6.000000');
});

it('uses the incoming cost when there was no stock', function () {
    config(['inventory.stock.allow_negative' => true]);
    Stock::receive($this->variant, $this->wh1, 1, '100');
    Stock::issue($this->variant, $this->wh1, 3); // on hand -2

    Stock::receive($this->variant, $this->wh1, 5, '8');

    expect($this->variant->fresh()->average_cost)->toBe('8.000000');
});

it('reverses a receipt at its original cost', function () {
    Stock::receive($this->variant, $this->wh1, 10, '5');
    $second = Stock::receive($this->variant, $this->wh1, 10, '7');

    $reversal = app(ReverseMovementBatch::class)($second->batch)->movements->first();

    expect($reversal->total_cost)->toBe('70.000000')
        ->and($this->variant->fresh()->average_cost)->toBe('5.000000')
        ->and(Stock::onHand($this->variant))->toBe('10.000000');
});

it('values receipts without a cost at the current average', function () {
    Stock::receive($this->variant, $this->wh1, 10, '4');

    expect(Stock::receive($this->variant, $this->wh1, 5)->movements->first()->total_cost)->toBe('20.000000');
});

it('keeps a separate average per location when scoped', function () {
    config(['inventory.costing.scope' => 'location']);
    Stock::receive($this->variant, $this->wh1, 10, '5');
    Stock::receive($this->variant, $this->wh2, 10, '9');

    expect(Stock::issue($this->variant, $this->wh2, 1)->movements->first()->total_cost)->toBe('9.000000');

    Stock::transfer($this->variant, $this->wh1, $this->wh2, 5);
    $level = StockLevel::query()->where('location_id', $this->wh2->id)->first();

    // (9 x 9 + 5 x 5) / 14
    expect($level->average_cost)->toBe('7.571429');
});

it('maintains the variant-wide average in location scope', function () {
    config(['inventory.costing.scope' => 'location']);
    Stock::receive($this->variant, $this->wh1, 10, '5');
    Stock::receive($this->variant, $this->wh2, 10, '9');

    expect($this->variant->fresh()->average_cost)->toBe('7.000000');

    Stock::issue($this->variant, $this->wh2, 1);

    // (20 x 7 - 9) / 19
    expect($this->variant->fresh()->average_cost)->toBe('6.894737');

    // A location with no history values an uncosted receipt at the variant-wide average.
    $wh3 = Stock::location('WH3');
    expect(Stock::receive($this->variant, $wh3, 1)->movements->first()->total_cost)->toBe('6.894737');
});

it('supports standard costing', function () {
    config(['inventory.costing.method' => 'standard']);
    app()->forgetInstance(CostingMethod::class);
    $variant = Stock::variant(['defaultVariant' => new \Eloysium\Inventory\Data\VariantData(standardCost: '2.5')]);

    expect(Stock::receive($variant, $this->wh1, 4, '99')->movements->first()->total_cost)->toBe('10.000000');
});

it('rejects unknown costing methods', function () {
    config(['inventory.costing.method' => 'fifo']);

    app(CostingMethod::class);
})->throws(InvalidConfiguration::class);
