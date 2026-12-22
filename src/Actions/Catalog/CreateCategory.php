<?php

namespace Eloysium\Inventory\Actions\Catalog;

use Eloysium\Inventory\Data\CategoryData;
use Eloysium\Inventory\Exceptions\InvalidCategory;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Category;
use Illuminate\Support\Str;

final class CreateCategory
{
    public function __invoke(CategoryData $data): Category
    {
        $model = Inventory::model('category', Category::class);

        $parent = $data->parentId ? $model::query()->findOrFail($data->parentId) : null;
        $max = (int) config('inventory.categories.max_depth', 5);

        if ($parent && $parent->depth() + 1 > $max) {
            throw InvalidCategory::tooDeep($max);
        }

        $category = new $model([
            'parent_id' => $parent?->id,
            'name' => $data->name,
            'slug' => self::uniqueSlug($data->slug ?? $data->name),
            'sort_order' => $data->sortOrder,
        ]);
        $category->setCustomFields($data->customFields);
        $category->save();

        return $category;
    }

    public static function uniqueSlug(string $source, ?int $ignoreId = null): string
    {
        $model = Inventory::model('category', Category::class);

        $base = Str::slug($source) ?: 'category';
        $slug = $base;
        $i = 2;

        while ($model::withTrashed()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
