<?php

use Eloysium\Inventory\Actions\Catalog\CreateProduct;
use Eloysium\Inventory\Actions\Units\ConvertQuantity;
use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Data\ProductData;
use Eloysium\Inventory\Data\ProductUnitData;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Exceptions\InvalidUnitConversion;

it('converts product units to the base unit and back', function () {
    $product = app(CreateProduct::class)(new ProductData('Pens', 'pcs', units: [new ProductUnitData('box', '12')]));
    $convert = app(ConvertQuantity::class);

    expect((string) $convert->toBase($product, '2', 'box'))->toBe('24.000000')
        ->and((string) $convert->fromBase($product, '30', 'box'))->toBe('2.500000')
        ->and((string) $convert->toBase($product, '5', 'pcs'))->toBe('5.000000');
});

it('converts within a dimension using configured factors', function () {
    $product = app(CreateProduct::class)(new ProductData('Rice', 'kg'));

    expect((string) app(ConvertQuantity::class)->toBase($product, '1500', 'g'))->toBe('1.500000');
});

it('enforces base unit precision', function () {
    $product = app(CreateProduct::class)(new ProductData('Pens', 'pcs'));

    app(ConvertQuantity::class)->toBase($product, '0.5', 'pcs');
})->throws(InvalidQuantity::class);

it('refuses conversions across dimensions without a product unit', function () {
    $product = app(CreateProduct::class)(new ProductData('Pens', 'pcs'));

    app(ConvertQuantity::class)->toBase($product, '1', 'kg');
})->throws(InvalidUnitConversion::class);

it('generates sequential document numbers from config', function () {
    $numbers = app(NumberGenerator::class);

    expect($numbers->next('adjustment'))->toBe('ADJ-000001')
        ->and($numbers->next('adjustment'))->toBe('ADJ-000002')
        ->and($numbers->next('transfer'))->toBe('TRF-000001');
});
