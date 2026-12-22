<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Concerns\HasCustomFields;
use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Enums\ProductType;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $ulid
 * @property int|null $category_id
 * @property string $name
 * @property string|null $description
 * @property ProductType $type
 * @property TrackingType $tracking_type
 * @property int $base_unit_id
 * @property int|null $default_variant_id
 * @property bool $is_active
 * @property-read Category|null $category
 * @property-read UnitOfMeasure $baseUnit
 * @property-read Variant|null $defaultVariant
 */
class Product extends InventoryModel
{
    use HasCustomFields;
    use HasPublicUlid;
    use SoftDeletes;

    protected string $baseTable = 'products';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return [
            'type' => ProductType::class,
            'tracking_type' => TrackingType::class,
            'is_active' => 'boolean',
        ];
    }

    public static function customFieldEntity(): string
    {
        return 'product';
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('category', Category::class), 'category_id');
    }

    /** @return BelongsTo<UnitOfMeasure, $this> */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('unit', UnitOfMeasure::class), 'base_unit_id');
    }

    /** @return HasMany<Variant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(Inventory::model('variant', Variant::class), 'product_id');
    }

    /** @return BelongsTo<Variant, $this> */
    public function defaultVariant(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('variant', Variant::class), 'default_variant_id');
    }

    /** @return HasMany<ProductUnit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(Inventory::model('product_unit', ProductUnit::class), 'product_id');
    }
}
