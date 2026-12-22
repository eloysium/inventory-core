<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Exceptions\InvalidCategory;
use Eloysium\Inventory\Exceptions\UnknownAttribute;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Category;

final class UpdateCategory
{
    private const ALLOWED = ['name', 'slug', 'parent_id', 'sort_order', 'custom_fields'];

    /** @param array<string, mixed> $attributes */
    public function __invoke(Category $category, array $attributes): Category
    {
        foreach (array_keys($attributes) as $key) {
            if (! in_array($key, self::ALLOWED, true)) {
                throw UnknownAttribute::for('category', (string) $key);
            }
        }

        if (array_key_exists('parent_id', $attributes)) {
            $this->assertValidParent($category, $attributes['parent_id'] === null ? null : (int) $attributes['parent_id']);
            $category->parent_id = $attributes['parent_id'] === null ? null : (int) $attributes['parent_id'];
            $category->unsetRelation('parent');
        }

        if (isset($attributes['name'])) {
            $category->name = (string) $attributes['name'];
        }

        if (isset($attributes['slug'])) {
            $category->slug = CreateCategory::uniqueSlug((string) $attributes['slug'], $category->id);
        }

        if (isset($attributes['sort_order'])) {
            $category->sort_order = (int) $attributes['sort_order'];
        }

        if (isset($attributes['custom_fields']) && is_array($attributes['custom_fields'])) {
            /** @var array<string, mixed> $fields */
            $fields = $attributes['custom_fields'];
            $category->setCustomFields($fields);
        }

        $category->save();

        return $category;
    }

    private function assertValidParent(Category $category, ?int $parentId): void
    {
        if ($parentId === null) {
            return;
        }

        $model = Inventory::model('category', Category::class);
        $node = $model::query()->findOrFail($parentId);

        // Walk up from the new parent: meeting the category itself means a cycle.
        for ($walker = $node; $walker; $walker = $walker->parent) {
            if ($walker->id === $category->id) {
                throw InvalidCategory::cycle();
            }
        }

        $max = (int) config('inventory.categories.max_depth', 5);

        if ($node->depth() + $this->subtreeHeight($category) > $max) {
            throw InvalidCategory::tooDeep($max);
        }
    }

    /** Levels in the category's subtree, counting itself. */
    private function subtreeHeight(Category $category): int
    {
        $height = 0;

        // Include soft-deleted children: restoring them must not exceed max depth.
        foreach ($category->children()->withTrashed()->get() as $child) {
            $height = max($height, $this->subtreeHeight($child));
        }

        return $height + 1;
    }
}
