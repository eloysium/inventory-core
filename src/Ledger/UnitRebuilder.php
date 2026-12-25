<?php

namespace Eloysium\Inventory\Ledger;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Enums\StockUnitStatus;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\VariantLocks;
use Generator;
use Illuminate\Support\Facades\DB;

/**
 * Compares each serial unit's location, status, cost and last movement with its newest
 * movement, and repairs them. Counterpart of LevelRebuilder.
 */
final class UnitRebuilder
{
    private const CHUNK = 500;

    /**
     * @return list<array{variant_id: int, serial_number: string, ledger: string, unit: string}>
     */
    public function drift(?int $variantId = null): array
    {
        $suspects = [];

        foreach ($this->drifted($variantId) as [$unit]) {
            $suspects[$unit->variant_id][] = $unit->id;
        }

        $drift = [];

        // A posting between reading the units and their movements looks like drift: look again
        // with the variant locked, one at a time so postings are barely held up.
        foreach ($suspects as $id => $unitIds) {
            array_push($drift, ...DB::transaction(function () use ($id, $unitIds): array {
                VariantLocks::acquire([$id]);

                return $this->describeDrift($id, $unitIds);
            }));
        }

        return $drift;
    }

    /**
     * @param  list<int>  $unitIds
     * @return list<array{variant_id: int, serial_number: string, ledger: string, unit: string}>
     */
    private function describeDrift(int $variantId, array $unitIds): array
    {
        $drift = [];

        foreach ($this->drifted($variantId, $unitIds) as [$unit, $expected]) {
            $drift[] = [
                'variant_id' => $unit->variant_id,
                'serial_number' => $unit->serial_number,
                'ledger' => self::describe($expected),
                'unit' => self::describe($unit),
            ];
        }

        return $drift;
    }

    /** Fix every drifted unit. Returns the number of units changed. */
    public function rebuild(?int $variantId = null): int
    {
        return DB::transaction(function () use ($variantId): int {
            // Ledger writers hold the variant lock, so units and movements are stable from here on.
            Inventory::model('variant', Variant::class)::query()->withTrashed()
                ->when($variantId, fn ($q) => $q->whereKey($variantId))
                ->orderBy('id')->lockForUpdate()->get(['id']);

            $changed = 0;

            foreach ($this->drifted($variantId) as [, $expected]) {
                $expected->save();
                $changed++;
            }

            return $changed;
        });
    }

    /**
     * @param  list<int>|null  $unitIds  Only these units.
     * @return Generator<int, array{StockUnit, StockUnit}> The stored unit, and how the ledger says it should be.
     */
    private function drifted(?int $variantId, ?array $unitIds = null): Generator
    {
        $units = Inventory::model('stock_unit', StockUnit::class)::query()
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId))
            ->when($unitIds !== null, fn ($q) => $q->whereKey($unitIds))
            ->lazyById(self::CHUNK)->chunk(self::CHUNK);

        $movements = Inventory::model('stock_movement', StockMovement::class);

        foreach ($units as $chunk) {
            $newestIds = $movements::query()->whereIn('stock_unit_id', $chunk->pluck('id')->all())
                ->groupBy('stock_unit_id')->selectRaw('max(id) as id')->toBase()->pluck('id')->all();
            $newest = $movements::query()->with('toLocation')->whereKey($newestIds)->get()->keyBy('stock_unit_id');

            foreach ($chunk as $unit) {
                $expected = clone $unit;
                $last = $newest[$unit->id] ?? null;
                $expected->last_movement_id = $last?->id;

                if ($last === null) {
                    $expected->location_id = null;
                    $expected->status = StockUnitStatus::Registered;
                    $expected->unit_cost = null;
                } else {
                    $expected->follow($last->toLocation, $last->total_cost, $last->reverses_id !== null);
                }

                if (self::describe($expected) !== self::describe($unit)) {
                    yield [$unit, $expected];
                }
            }
        }
    }

    private static function describe(StockUnit $unit): string
    {
        $location = $unit->location_id === null ? 'nowhere' : "location {$unit->location_id}";
        $cost = $unit->unit_cost === null ? 'no cost' : 'cost '.BigDecimal::of($unit->unit_cost);

        $movement = $unit->last_movement_id === null ? 'never moved' : "last movement {$unit->last_movement_id}";

        return "{$unit->status->value}, {$location}, {$cost}, {$movement}";
    }
}
