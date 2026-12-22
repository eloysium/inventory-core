<?php

use Eloysium\Inventory\Actions\Catalog\CreateProduct;
use Eloysium\Inventory\Data\ProductData;
use Eloysium\Inventory\Exceptions\CustomFieldValidationFailed;
use Eloysium\Inventory\Models\CustomFieldDefinition;
use Eloysium\Inventory\Support\CustomFields;

beforeEach(function () {
    CustomFieldDefinition::query()->create(['entity' => 'product', 'key' => 'brand', 'label' => 'Brand', 'type' => 'text', 'is_required' => true]);
    CustomFieldDefinition::query()->create(['entity' => 'product', 'key' => 'color', 'label' => 'Color', 'type' => 'select', 'options' => ['red', 'blue']]);
    CustomFieldDefinition::query()->create(['entity' => 'product', 'key' => 'tags', 'label' => 'Tags', 'type' => 'multiselect', 'options' => ['new', 'sale']]);
    CustomFieldDefinition::query()->create(['entity' => 'product', 'key' => 'warranty_months', 'label' => 'Warranty', 'type' => 'number', 'rules' => ['min:0', 'max:120']]);
});

function productWith(array $fields)
{
    return app(CreateProduct::class)(new ProductData('Widget', 'pcs', customFields: $fields));
}

it('stores valid custom fields', function () {
    $product = productWith(['brand' => 'Acme', 'color' => 'red', 'tags' => ['sale'], 'warranty_months' => 12]);

    expect($product->fresh()->customField('brand'))->toBe('Acme')
        ->and($product->customField('tags'))->toBe(['sale'])
        ->and($product->customField('missing', 'default'))->toBe('default');
});

it('rejects invalid custom fields', function (array $fields, string $errorKey) {
    try {
        productWith($fields);
        $this->fail('Expected validation to fail.');
    } catch (CustomFieldValidationFailed $e) {
        expect($e->errors())->toHaveKey($errorKey)
            ->and($e->errorCode())->toBe('custom_field_validation_failed');
    }
})->with([
    'missing required' => [['color' => 'red'], 'brand'],
    'bad option' => [['brand' => 'A', 'color' => 'green'], 'color'],
    'bad multiselect item' => [['brand' => 'A', 'tags' => ['old']], 'tags.0'],
    'definition rule' => [['brand' => 'A', 'warranty_months' => 500], 'warranty_months'],
    'unknown key' => [['brand' => 'A', 'nope' => 1], 'nope'],
]);

it('exposes rules for UIs', function () {
    $rules = app(CustomFields::class)->rulesFor('product');

    expect($rules)->toHaveKeys(['brand', 'color', 'tags', 'tags.*', 'warranty_months'])
        ->and($rules['brand'])->toContain('required')
        ->and($rules['warranty_months'])->toContain('min:0');
});

it('casts values to their declared type', function () {
    CustomFieldDefinition::query()->create(['entity' => 'product', 'key' => 'fragile', 'label' => 'Fragile', 'type' => 'boolean']);
    CustomFieldDefinition::query()->create(['entity' => 'product', 'key' => 'weight', 'label' => 'Weight', 'type' => 'decimal']);

    $product = productWith(['brand' => 'Acme', 'warranty_months' => '12', 'fragile' => '1', 'weight' => '1.50']);
    $fields = $product->fresh()->custom_fields;

    expect($fields['warranty_months'])->toBe(12)
        ->and($fields['fragile'])->toBeTrue()
        ->and($fields['weight'])->toBe('1.50');
});

it('keeps updating records after a definition is deleted', function () {
    $product = productWith(['brand' => 'Acme', 'color' => 'red']);
    CustomFieldDefinition::query()->where('key', 'color')->delete();

    $product->fresh()->setCustomFields(['brand' => 'Other'])->save();

    expect($product->fresh()->custom_fields)->toBe(['brand' => 'Other']);
});
