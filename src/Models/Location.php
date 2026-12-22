<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Concerns\HasCustomFields;
use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Physical (warehouse > zone > bin) and virtual (suppliers, customers,
 * adjustment, transit, scrap) locations in one tree.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $parent_id
 * @property LocationType $type
 * @property LocationUsage $usage
 * @property string $code
 * @property string $full_code
 * @property string $name
 * @property bool $is_stockable
 * @property bool $is_active
 * @property bool $is_system
 * @property-read Location|null $parent
 */
class Location extends InventoryModel
{
    use HasCustomFields;
    use HasPublicUlid;

    public const PATH_SEPARATOR = '/';

    protected string $baseTable = 'locations';

    protected $guarded = ['id', 'ulid'];

    protected function casts(): array
    {
        return [
            'type' => LocationType::class,
            'usage' => LocationUsage::class,
            'is_stockable' => 'boolean',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
        ];
    }

    public static function customFieldEntity(): string
    {
        return 'location';
    }

    /** The system virtual location for a usage (suppliers, customers, ...). */
    public static function system(LocationUsage $usage): static
    {
        /** @var static|null $location */
        $location = static::query()->where('is_system', true)->where('usage', $usage->value)->first();

        return $location ?? throw InvalidLocation::systemMissing($usage->value);
    }

    /** @return BelongsTo<Location, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('location', Location::class), 'parent_id');
    }

    /** @return HasMany<Location, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Inventory::model('location', Location::class), 'parent_id');
    }

    /**
     * All locations below this one (not including itself).
     *
     * @return Builder<Location>
     */
    public function descendants(): Builder
    {
        $model = Inventory::model('location', Location::class);

        // Explicit ESCAPE: SQLite has no default LIKE escape, and "_" is common in codes.
        return $model::query()->whereRaw(
            'full_code like ? escape ?',
            [self::escapeLike($this->full_code).self::PATH_SEPARATOR.'%', '!'],
        );
    }

    public function isDescendantOf(Location $other): bool
    {
        return str_starts_with($this->full_code, $other->full_code.self::PATH_SEPARATOR);
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
