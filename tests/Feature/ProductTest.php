<?php

use Eloysium\Inventory\Actions\Catalog\ArchiveProduct;
use Eloysium\Inventory\Actions\Catalog\ArchiveVariant;
use Eloysium\Inventory\Actions\Catalog\CreateCategory;
use Eloysium\Inventory\Actions\Catalog\CreateProduct;
use Eloysium\Inventory\Actions\Catalog\CreateVariant;
use Eloysium\Inventory\Actions\Catalog\SetDefaultVariant;
use Eloysium\Inventory\Actions\Catalog\UpdateProduct;
use Eloysium\Inventory\Actions\Catalog\UpdateVariant;
use Eloysium\Inventory\Data\CategoryData;
use Eloysium\Inventory\Data\ProductData;
use Eloysium\Inventory\Data\ProductUnitData;
use Eloysium\Inventory\Data\VariantData;
use Eloysium\Inventory\Enums\ProductType;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Exceptions\InvalidProduct;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use Eloysium\Inventory\Exceptions\InvalidUnitConversion;
use Eloysium\Inventory\Exceptions\UnknownAttribute;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\Variant;

function makeProduct(array $overrides = []): Product
{
    return app(CreateProduct::class)(new ProductData(...array_merge(['name' => 'Widget', 'baseUnit' => 'pcs'], $overrides)));
}

it('creates a product with a default variant and generated SKU', function () {
    $category = app(CreateCategory::class)(new CategoryData('Electronics'));

    $product = makeProduct(['categoryId' => $category->id]);

    expect($product->type)->toBe(ProductType::Stockable)
        ->and($product->tracking_type)->toBe(TrackingType::Quantity)
        ->and($product->baseUnit->code)->toBe('pcs')
        ->and($product->variants)->toHaveCount(1)
        ->and($product->defaultVariant->sku)->toBe('ELE-00001')
        ->and($product->defaultVariant->isDefault())->toBeTrue();

    expect(makeProduct(['categoryId' => $category->id])->defaultVariant->sku)->toBe('ELE-00002')
        ->and(makeProduct()->defaultVariant->sku)->toBe('SKU-00001');
});

it('uses a given SKU and rejects duplicates, including archived ones', function () {
    $product = makeProduct(['defaultVariant' => new VariantData(sku: 'ABC-1')]);
    expect($product->defaultVariant->sku)->toBe('ABC-1');

    app(CreateVariant::class)($product, new VariantData(sku: 'ABC-2'))->delete();

    app(CreateVariant::class)($product, new VariantData(sku: 'ABC-2'));
})->throws(InvalidProduct::class);

it('stores alternative units', function () {
    $product = makeProduct(['units' => [new ProductUnitData('box', '12', isPurchaseDefault: true)]]);

    expect($product->units)->toHaveCount(1)
        ->and($product->units->first()->factor)->toBe('12.000000')
        ->and($product->units->first()->unit->code)->toBe('box');
});

it('rejects the base unit as an alternative unit and non-positive factors', function (array $units, string $exception) {
    expect(fn () => makeProduct(['units' => $units]))->toThrow($exception);
})->with([
    'base unit' => [[new ProductUnitData('pcs', '1')], InvalidUnitConversion::class],
    'zero factor' => [[new ProductUnitData('box', '0')], InvalidQuantity::class],
]);

it('rolls back the product when a unit fails', function () {
    try {
        makeProduct(['units' => [new ProductUnitData('nope', '2')]]);
    } catch (InvalidUnitConversion) {
    }

    expect(Product::withTrashed()->count())->toBe(0)
        ->and(Variant::withTrashed()->count())->toBe(0);
});

it('requires the feature flag for batch and serial tracking', function (TrackingType $type, string $feature) {
    expect(fn () => makeProduct(['trackingType' => $type]))->toThrow(InvalidProduct::class);

    config(["inventory.features.{$feature}" => true]);

    expect(makeProduct(['trackingType' => $type])->tracking_type)->toBe($type);
})->with([
    [TrackingType::Batch, 'lots'],
    [TrackingType::Serial, 'serials'],
]);

it('updates descriptive attributes only', function () {
    $product = makeProduct();

    app(UpdateProduct::class)($product, ['name' => 'Gadget', 'is_active' => false]);
    expect($product->fresh()->name)->toBe('Gadget')->and($product->fresh()->is_active)->toBeFalse();

    app(UpdateProduct::class)($product, ['tracking_type' => 'serial']);
})->throws(UnknownAttribute::class);

it('updates variants and keeps SKUs unique', function () {
    $product = makeProduct();
    $other = app(CreateVariant::class)($product, new VariantData(sku: 'TAKEN'));

    app(UpdateVariant::class)($other, ['name' => 'Blue / M', 'standard_cost' => '10.5']);
    expect($other->fresh()->standard_cost)->toBe('10.500000');

    app(UpdateVariant::class)($product->defaultVariant, ['sku' => 'TAKEN']);
})->throws(InvalidProduct::class);

it('protects the default variant from archiving', function () {
    $product = makeProduct();

    app(ArchiveVariant::class)($product->defaultVariant);
})->throws(InvalidProduct::class);

it('switches the default variant, then archives the old one', function () {
    $product = makeProduct();
    $old = $product->defaultVariant;
    $new = app(CreateVariant::class)($product, new VariantData(name: 'Large'));

    app(SetDefaultVariant::class)($product, $new);
    app(ArchiveVariant::class)($old->fresh());

    expect($product->fresh()->default_variant_id)->toBe($new->id)
        ->and(Variant::withTrashed()->find($old->id)->trashed())->toBeTrue();
});

it('refuses a variant from another product as default', function () {
    $a = makeProduct();
    $b = makeProduct(['name' => 'Other']);

    app(SetDefaultVariant::class)($a, $b->defaultVariant);
})->throws(InvalidProduct::class);

it('archives a product and its variants', function () {
    $product = makeProduct();
    app(CreateVariant::class)($product, new VariantData);

    app(ArchiveProduct::class)($product);

    expect(Product::query()->count())->toBe(0)
        ->and(Variant::query()->count())->toBe(0)
        ->and(Variant::withTrashed()->where('is_active', false)->count())->toBe(2);
});

it('normalizes SKUs so uniqueness is the same on every database', function () {
    $product = makeProduct(['defaultVariant' => new VariantData(sku: ' abc-1 ', barcode: ' 4800 ')]);

    expect($product->defaultVariant->sku)->toBe('ABC-1')
        ->and($product->defaultVariant->barcode)->toBe('4800');

    app(CreateVariant::class)($product, new VariantData(sku: 'Abc-1'));
})->throws(InvalidProduct::class);

it('rejects SKUs longer than the column', function () {
    makeProduct(['defaultVariant' => new VariantData(sku: str_repeat('X', 65))]);
})->throws(InvalidProduct::class);

it('archives every variant even beyond one page', function () {
    $product = makeProduct();
    foreach (range(1, 5) as $i) {
        app(CreateVariant::class)($product, new VariantData);
    }

    app(ArchiveProduct::class)($product);

    expect(Variant::query()->count())->toBe(0)
        ->and(Variant::withTrashed()->where('is_active', true)->count())->toBe(0);
});

it('refuses SKU patterns without a sequence token', function () {
    config(['inventory.sku.pattern' => 'FIXED']);

    makeProduct();
})->throws(\Eloysium\Inventory\Exceptions\InvalidConfiguration::class);
