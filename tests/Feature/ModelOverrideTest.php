<?php

use Eloysium\Inventory\Actions\Catalog\CreateProduct;
use Eloysium\Inventory\Data\ProductData;
use Eloysium\Inventory\Exceptions\InvalidConfiguration;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Tests\Fixtures\CustomProduct;

it('uses configured model overrides in actions and relations', function () {
    config(['inventory.models.product' => CustomProduct::class]);

    $product = app(CreateProduct::class)(new ProductData('Widget', 'pcs'));

    expect($product)->toBeInstanceOf(CustomProduct::class)
        ->and($product->shout())->toBe('WIDGET')
        ->and($product->defaultVariant->product)->toBeInstanceOf(CustomProduct::class);
});

it('fails clearly for unknown model keys', function () {
    Inventory::model('nope', \Illuminate\Database\Eloquent\Model::class);
})->throws(InvalidConfiguration::class);
