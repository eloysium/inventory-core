<?php

use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Support\Quantity;

it('normalizes to six decimal places', function () {
    expect((string) Quantity::of('12'))->toBe('12.000000')
        ->and((string) Quantity::of(3))->toBe('3.000000')
        ->and((string) Quantity::of('0.5'))->toBe('0.500000');
});

it('rejects floats, non-numeric strings and excess precision', function (mixed $value) {
    Quantity::of($value);
})->with([
    'float' => [0.1],
    'text' => ['abc'],
    'seven decimals' => ['1.0000001'],
])->throws(InvalidQuantity::class);

it('does exact arithmetic', function () {
    $q = Quantity::of('0.1')->plus('0.2');

    expect($q->isEqualTo('0.3'))->toBeTrue()
        ->and((string) $q->minus('0.3'))->toBe('0.000000')
        ->and((string) Quantity::of('2')->multipliedBy('12'))->toBe('24.000000');
});

it('rounds division half-up to six places', function () {
    expect((string) Quantity::of('1')->dividedBy('3'))->toBe('0.333333')
        ->and((string) Quantity::of('2')->dividedBy('3'))->toBe('0.666667');
});

it('checks precision against a unit', function () {
    expect(Quantity::of('2')->assertPrecision(0))->toBeInstanceOf(Quantity::class);

    Quantity::of('2.5')->assertPrecision(0);
})->throws(InvalidQuantity::class);

it('reports sign', function () {
    expect(Quantity::of('-1')->isNegative())->toBeTrue()
        ->and(Quantity::zero()->isZero())->toBeTrue()
        ->and(Quantity::of('1')->isPositive())->toBeTrue()
        ->and((string) Quantity::of('1')->negated())->toBe('-1.000000');
});

it('rejects non-positive quantities when required', function () {
    Quantity::of('0')->assertPositive();
})->throws(InvalidQuantity::class);
