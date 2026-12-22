<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Concerns\HasCustomFields;
use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The stockable item ("SKU"). Every product has at least one.
 *
 * @property int $id
 * @property string $ulid
 * @property int $product_id
 * @property string $sku
 * @property string|null $barcode
 * @property string|null $name
 * @property array<string, string>|null $options
 * @property bool $is_active
 * @property string|null $standard_cost
 * @property string $average_cost
 * @property-read Product $product
 */
class Variant extends InventoryModel
{
    use HasCustomFields;
    use HasPublicUlid;
    use SoftDeletes;

    protected string $baseTable = 'variants';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'is_active' => 'boolean',
            'standard_cost' => 'decimal:6',
            'average_cost' => 'decimal:6',
            'weight' => 'decimal:4',
            'length' => 'decimal:4',
            'width' => 'decimal:4',
            'height' => 'decimal:4',
        ];
    }

    public static function customFieldEntity(): string
    {
        return 'variant';
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('product', Product::class), 'product_id')->withTrashed();
    }

    public function displayName(): string
    {
        return $this->name ?? $this->product->name;
    }

    public function isDefault(): bool
    {
        return $this->product->default_variant_id === $this->id;
    }
}
