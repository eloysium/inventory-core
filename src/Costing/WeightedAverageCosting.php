<?php

namespace Eloysium\Inventory\Costing;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Contracts\CostingMethod;
use Eloysium\Inventory\Ledger\LedgerContext;
use Eloysium\Inventory\Ledger\PlannedMovement;
use Eloysium\Inventory\Models\Location;

/**
 * Moving weighted average cost (spec §6).
 *
 * Global scope: one average per variant (variants.average_cost) over all
 * projected stock. Location scope: one average per stock level, and the
 * variant-wide average is still maintained (it seeds levels with no history
 * and values stock overall). Levels are per lot, so batch products average per
 * lot and location under location scope.
 */
final class WeightedAverageCosting implements CostingMethod
{
    public function cost(PlannedMovement $line, LedgerContext $context): BigDecimal
    {
        $qty = $line->quantity->toBigDecimal();
        $perLocation = config('inventory.costing.scope') === 'location';

        if ($line->isIncoming()) {
            $total = $line->presetTotalCost
                ?? ($line->unitCost !== null
                    ? $qty->multipliedBy($line->unitCost)
                    : $qty->multipliedBy($this->average($context, $line, $perLocation ? $line->to : null)));
            $total = Costs::round($total);
            $this->absorb($context, $line, $perLocation ? $line->to : null, $qty, $total);

            if ($perLocation) {
                $this->absorb($context, $line, null, $qty, $total);
            }

            return $total;
        }

        if ($line->isOutgoing()) {
            $source = $perLocation ? $line->from : null;

            if ($line->presetTotalCost !== null) {
                // Reversing a receipt: take the stock out at its original cost.
                $total = Costs::round($line->presetTotalCost);
                $this->release($context, $line, $source, $qty, $total);
            } else {
                $total = Costs::round($qty->multipliedBy($this->average($context, $line, $source)));
            }

            // Stock leaving at a location's average can shift the variant-wide one.
            if ($perLocation) {
                $this->release($context, $line, null, $qty, $total);
            }

            return $total;
        }

        // Internal (transfer, transit): value moves with the stock; the variant-wide average is unchanged.
        if (! $perLocation) {
            return Costs::round($line->presetTotalCost ?? $qty->multipliedBy($this->average($context, $line, null)));
        }

        $total = Costs::round($line->presetTotalCost ?? $qty->multipliedBy($this->average($context, $line, $line->from)));
        $this->release($context, $line, $line->from, $qty, $total);
        $this->absorb($context, $line, $line->to, $qty, $total);

        return $total;
    }

    private function average(LedgerContext $context, PlannedMovement $line, ?Location $location): BigDecimal
    {
        $variant = $context->variant($line->variant->id);

        if ($location !== null) {
            $levelAverage = $context->level($variant->id, $location->id, $line->lotKey())->average_cost;

            if ($levelAverage !== null) {
                return BigDecimal::of($levelAverage);
            }
        }

        return BigDecimal::of($variant->average_cost);
    }

    private function quantity(LedgerContext $context, PlannedMovement $line, ?Location $location): BigDecimal
    {
        return $location !== null
            ? BigDecimal::of($context->level($line->variant->id, $location->id, $line->lotKey())->on_hand)
            : $context->variantOnHand($line->variant->id);
    }

    /** new = (oldQty x oldAvg + total) / (oldQty + qty); with no stock (or negative) the new cost wins. */
    private function absorb(LedgerContext $context, PlannedMovement $line, ?Location $location, BigDecimal $qty, BigDecimal $total): void
    {
        $oldQty = $this->quantity($context, $line, $location);

        $new = $oldQty->isGreaterThan(0)
            ? Costs::divide($oldQty->multipliedBy($this->average($context, $line, $location))->plus($total), $oldQty->plus($qty))
            : Costs::divide($total, $qty);

        $this->store($context, $line, $location, $new);
    }

    /**
     * Remove stock at a known cost; the average of what remains is recomputed.
     * A result below zero (more value taken out than the stock held, e.g.
     * reversing an expensive receipt after part of it was issued at a lower
     * average) is clamped to zero: the books then carry that difference as
     * unrecorded loss until the stock turns over.
     */
    private function release(LedgerContext $context, PlannedMovement $line, ?Location $location, BigDecimal $qty, BigDecimal $total): void
    {
        $oldQty = $this->quantity($context, $line, $location);
        $remaining = $oldQty->minus($qty);

        if (! $remaining->isGreaterThan(0)) {
            return; // Nothing left to average; keep the last known cost.
        }

        $new = Costs::divide($oldQty->multipliedBy($this->average($context, $line, $location))->minus($total), $remaining);

        $this->store($context, $line, $location, $new->isNegative() ? BigDecimal::zero() : $new);
    }

    private function store(LedgerContext $context, PlannedMovement $line, ?Location $location, BigDecimal $average): void
    {
        if ($location !== null) {
            $context->level($line->variant->id, $location->id, $line->lotKey())->average_cost = (string) $average;

            return;
        }

        $context->variant($line->variant->id)->average_cost = (string) $average;
    }
}
