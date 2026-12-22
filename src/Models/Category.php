<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Concerns\HasCustomFields;
use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $ulid
 * @property int|null $parent_id
 * @property string $name
 * @property string $slug
 * @property int $sort_order
 * @property-read Category|null $parent
 */
class Category extends InventoryModel
{
    use HasCustomFields;
    use HasPublicUlid;
    use SoftDeletes;

    protected string $baseTable = 'categories';

    protected $guarded = ['id', 'ulid'];

    public static function customFieldEntity(): string
    {
        return 'category';
    }

    /** @return BelongsTo<Category, $this> */
    public function parent(): BelongsTo
    {
        // withTrashed: depth and cycle checks must see soft-deleted ancestors too.
        return $this->belongsTo(Inventory::model('category', Category::class), 'parent_id')->withTrashed();
    }

    /** @return HasMany<Category, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Inventory::model('category', Category::class), 'parent_id');
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Inventory::model('product', Product::class), 'category_id');
    }

    /** Number of levels from the root (root = 1). */
    public function depth(): int
    {
        $depth = 1;
        $node = $this;

        while ($node->parent) {
            $node = $node->parent;
            $depth++;
        }

        return $depth;
    }
}
