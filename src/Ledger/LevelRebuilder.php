<?php

namespace Eloysium\Inventory\Ledger;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\StockMovement;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Decimals;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Support\Facades\DB;

/**
 * Compares stock_levels.on_hand with the ledger (invariant §5.3 #8) and
 * rebuilds it. Averages are costing history and are not rebuilt.
 */
final class LevelRebuilder
{
    /**
     * @return list<array{variant_id: int, location_id: int, lot_id: int|null, ledger: string, level: string}>
     */
    public function drift(?int $variantId = null): array
    {
        $suspects = array_unique(array_column($this->compare($variantId), 'variant_id'));
        $drift = [];

        // A posting between reading the ledger and the levels looks like drift: look again
        // with the variant locked, one at a time so postings are barely held up.
        foreach ($suspects as $id) {
            array_push($drift, ...DB::transaction(function () use ($id): array {
                VariantLocks::acquire([$id]);

                return $this->compare($id);
            }));
        }

        return $drift;
    }

    /**
     * @return list<array{variant_id: int, location_id: int, lot_id: int|null, ledger: string, level: string}>
     */
    private function compare(?int $variantId): array
    {
        $expected = $this->ledgerBalances($variantId);
        $actual = [];

        $levels = Inventory::model('stock_level', StockLevel::class)::query()
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId))
            ->get(['variant_id', 'location_id', 'lot_key', 'on_hand']);

        foreach ($levels as $level) {
            $actual[LedgerContext::key($level->variant_id, $level->location_id, $level->lot_key)] = BigDecimal::of($level->on_hand);
        }

        $drift = [];

        foreach (array_unique([...array_keys($expected), ...array_keys($actual)]) as $key) {
            $ledger = $expected[$key] ?? BigDecimal::zero();
            $level = $actual[$key] ?? BigDecimal::zero();

            if (! $ledger->isEqualTo($level)) {
                [$v, $l, $lot] = array_map('intval', explode(':', (string) $key));
                $drift[] = ['variant_id' => $v, 'location_id' => $l, 'lot_id' => $lot === 0 ? null : $lot, 'ledger' => (string) $ledger, 'level' => (string) $level];
            }
        }

        return $drift;
    }

    /** Fix every drifted level. Returns the number of levels changed. */
    public function rebuild(?int $variantId = null): int
    {
        return DB::transaction(function () use ($variantId): int {
            // Same lock order as StockLedger (spec §5.1): variants, then levels.
            // Ledger writers hold the variant lock, so the movement sums below are stable.
            Inventory::model('variant', Variant::class)::query()
                ->withTrashed()
                ->when($variantId, fn ($q) => $q->whereKey($variantId))
                ->orderBy('id')->lockForUpdate()->get(['id']);

            $model = Inventory::model('stock_level', StockLevel::class);
            $model::query()
                ->when($variantId, fn ($q) => $q->where('variant_id', $variantId))
                ->orderBy('variant_id')->orderBy('location_id')->orderBy('lot_key')
                ->lockForUpdate()->get(['id']);

            $drift = $this->compare($variantId);

            foreach ($drift as $row) {
                $model::query()->updateOrCreate(
                    ['variant_id' => $row['variant_id'], 'location_id' => $row['location_id'], 'lot_key' => $row['lot_id'] ?? 0],
                    ['lot_id' => $row['lot_id'], 'on_hand' => $row['ledger']],
                );
            }

            return count($drift);
        });
    }

    /** @return array<string, BigDecimal> */
    private function ledgerBalances(?int $variantId): array
    {
        $projected = Inventory::model('location', Location::class)::query()
            ->whereIn('usage', [LocationUsage::Internal->value, LocationUsage::Transit->value])
            ->pluck('id')->all();

        $balances = [];
        $movements = Inventory::model('stock_movement', StockMovement::class);

        foreach (['to_location_id' => 'plus', 'from_location_id' => 'minus'] as $column => $op) {
            $rows = $movements::query()
                ->when($variantId, fn ($q) => $q->where('variant_id', $variantId))
                ->whereIn($column, $projected)
                ->groupBy('variant_id', $column, 'lot_id')
                ->selectRaw("variant_id, {$column} as location_id, lot_id, sum(quantity) as total")
                ->toBase()->get();

            foreach ($rows as $row) {
                $key = LedgerContext::key((int) $row->variant_id, (int) $row->location_id, (int) $row->lot_id);
                $balances[$key] = ($balances[$key] ?? BigDecimal::zero())->{$op}(Decimals::fromDatabase($row->total));
            }
        }

        return $balances;
    }
}
