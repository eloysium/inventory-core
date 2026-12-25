<?php

namespace Eloysium\Inventory\Models;

use Eloysium\Inventory\Concerns\HasCustomFields;
use Eloysium\Inventory\Concerns\HasPublicUlid;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Enums\StockUnitStatus;
use Eloysium\Inventory\Inventory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One serial-numbered unit of a serial-tracked variant. Its location, status
 * and cost follow its movements; only the ledger writes them.
 *
 * @property int $id
 * @property string $ulid
 * @property int $variant_id
 * @property string $serial_number
 * @property int|null $lot_id
 * @property int|null $location_id
 * @property StockUnitStatus $status
 * @property string|null $unit_cost
 * @property int|null $last_movement_id
 * @property-read Variant $variant
 * @property-read Lot|null $lot
 * @property-read Location|null $location
 */
class StockUnit extends InventoryModel
{
    use HasCustomFields;
    use HasPublicUlid;

    protected string $baseTable = 'stock_units';

    protected $guarded = ['id', 'ulid'];

    protected $attributes = ['status' => 'registered'];

    protected function casts(): array
    {
        return [
            'variant_id' => 'integer',
            'lot_id' => 'integer',
            'location_id' => 'integer',
            'status' => StockUnitStatus::class,
            'unit_cost' => 'decimal:6',
            'last_movement_id' => 'integer',
        ];
    }

    public static function customFieldEntity(): string
    {
        return 'stock_unit';
    }

    /**
     * Take on the state a movement leaves the unit in (does not save).
     * Undoing the movement that brought it in makes it registered again, as
     * if it had never been received.
     *
     * @internal Only the ledger and its rebuilder call this.
     */
    public function follow(Location $to, string $cost, bool $isReversal): void
    {
        if ($isReversal && ! $to->usage->isProjected()) {
            $this->location_id = null;
            $this->status = StockUnitStatus::Registered;
            $this->unit_cost = null;

            return;
        }

        // A reservation moves with its unit between physical locations.
        $keepsReservation = $this->status === StockUnitStatus::Reserved && $to->usage === LocationUsage::Internal;

        $this->location_id = $to->id;
        $this->status = $keepsReservation ? StockUnitStatus::Reserved : StockUnitStatus::at($to->usage);
        $this->unit_cost = $cost;
    }

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('variant', Variant::class), 'variant_id')->withTrashed();
    }

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('lot', Lot::class), 'lot_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Inventory::model('location', Location::class), 'location_id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(Inventory::model('stock_movement', StockMovement::class), 'stock_unit_id');
    }
}
