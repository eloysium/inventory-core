<?php

use Eloysium\Inventory\Actions\Catalog\CreateCategory;
use Eloysium\Inventory\Actions\Catalog\UpdateCategory;
use Eloysium\Inventory\Data\CategoryData;
use Eloysium\Inventory\Exceptions\InvalidCategory;
use Eloysium\Inventory\Exceptions\UnknownAttribute;

it('creates categories with unique slugs', function () {
    $create = app(CreateCategory::class);

    $a = $create(new CategoryData('Office Supplies'));
    $b = $create(new CategoryData('Office Supplies'));

    expect($a->slug)->toBe('office-supplies')
        ->and($b->slug)->toBe('office-supplies-2')
        ->and($a->ulid)->not->toBeEmpty();
});

it('enforces max depth', function () {
    config(['inventory.categories.max_depth' => 2]);
    $create = app(CreateCategory::class);

    $root = $create(new CategoryData('Root'));
    $child = $create(new CategoryData('Child', $root->id));

    $create(new CategoryData('Grandchild', $child->id));
})->throws(InvalidCategory::class);

it('prevents moving a category under its own descendant', function () {
    $create = app(CreateCategory::class);
    $root = $create(new CategoryData('Root'));
    $child = $create(new CategoryData('Child', $root->id));

    app(UpdateCategory::class)($root, ['parent_id' => $child->id]);
})->throws(InvalidCategory::class);

it('counts the moved subtree height against max depth', function () {
    config(['inventory.categories.max_depth' => 3]);
    $create = app(CreateCategory::class);
    $a = $create(new CategoryData('A'));
    $b = $create(new CategoryData('B', $a->id)); // depth 2
    $x = $create(new CategoryData('X'));
    $create(new CategoryData('Y', $x->id));     // X has height 2

    // A node-only check (2 + 1 <= 3) would allow this; X/Y would end at depth 4.
    expect(fn () => app(UpdateCategory::class)($x, ['parent_id' => $b->id]))->toThrow(InvalidCategory::class);

    // A leaf can still move there.
    $leaf = $create(new CategoryData('Leaf'));
    app(UpdateCategory::class)($leaf, ['parent_id' => $b->id]);
    expect($leaf->fresh()->depth())->toBe(3);
});

it('sees soft-deleted ancestors when checking depth', function () {
    config(['inventory.categories.max_depth' => 2]);
    $create = app(CreateCategory::class);
    $root = $create(new CategoryData('Root'));
    $child = $create(new CategoryData('Child', $root->id));
    $root->delete();

    $create(new CategoryData('Grandchild', $child->id));
})->throws(InvalidCategory::class);

it('rejects unknown attributes', function () {
    $cat = app(CreateCategory::class)(new CategoryData('A'));

    app(UpdateCategory::class)($cat, ['ulid' => 'x']);
})->throws(UnknownAttribute::class);
