<?php

namespace Eloysium\Inventory\Queries;

use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Resolve;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only stock balances: StockQuery::for($variant)->at($warehouse)->withDescendants()->onHand().
 * Without at(), totals cover all physical (internal) locations; transit is excluded.
 */
final class StockQuery
{
    private ?Location $location = null;

    private bool $descendants = false;

    private function __construct(private readonly Variant $variant) {}

    public static function for(Variant|int $variant): self
    {
        return new self(Resolve::variant($variant));
    }

    public function at(Location|int $location): self
    {
        $this->location = Resolve::location($location);

        return $this;
    }

    public function withDescendants(bool $include = true): self
    {
        $this->descendants = $include;

        return $this;
    }

    public function onHand(): Quantity
    {
        return Quantity::of((string) ($this->query()->sum('on_hand') ?: '0'));
    }

    public function reserved(): Quantity
    {
        return Quantity::of((string) ($this->query()->sum('reserved') ?: '0'));
    }

    public function available(): Quantity
    {
        return $this->onHand()->minus($this->reserved());
    }

    /** @return Builder<StockLevel> */
    private function query(): Builder
    {
        $levels = Inventory::model('stock_level', StockLevel::class)::query()->where('variant_id', $this->variant->id);

        if ($this->location === null) {
            return $levels->whereIn('location_id', Inventory::model('location', Location::class)::query()
                ->where('usage', LocationUsage::Internal->value)->select('id'));
        }

        if (! $this->descendants) {
            return $levels->where('location_id', $this->location->id);
        }

        return $levels->where(fn ($q) => $q
            ->where('location_id', $this->location?->id)
            ->orWhereIn('location_id', $this->location?->descendants()->select('id')));
    }
}
