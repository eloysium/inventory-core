<?php

namespace Eloysium\Inventory\Ledger;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Support\Quantity;
use Illuminate\Database\Eloquent\Model;

/**
 * One line of a posting, before it is written.
 */
final readonly class PlannedMovement
{
    /**
     * @param  BigDecimal|null  $unitCost  Cost per base unit for incoming stock (receipts, additions).
     * @param  BigDecimal|null  $presetTotalCost  Fixed total cost; reversals use the original line's cost.
     * @param  Model|null  $source  The document line behind this movement; defaults to the batch source.
     * @param  string|null  $reason  Reason code for this line; defaults to the batch reason.
     * @param  Lot|null  $lot  Required for batch-tracked variants, null for all others.
     * @param  StockUnit|null  $unit  Required for serial-tracked variants (quantity 1), null for all others.
     */
    public function __construct(
        public Variant $variant,
        public Location $from,
        public Location $to,
        public Quantity $quantity,
        public ?BigDecimal $unitCost = null,
        public ?BigDecimal $presetTotalCost = null,
        public ?int $reversesId = null,
        public ?Model $source = null,
        public ?string $reason = null,
        public ?Lot $lot = null,
        public ?StockUnit $unit = null,
    ) {}

    /** stock_levels.lot_key of the balances this line touches. */
    public function lotKey(): int
    {
        return $this->lot === null ? 0 : $this->lot->id;
    }

    /** This line with a fixed total cost. */
    public function withTotalCost(BigDecimal $cost): self
    {
        return new self(
            $this->variant, $this->from, $this->to, $this->quantity, $this->unitCost, $cost,
            $this->reversesId, $this->source, $this->reason, $this->lot, $this->unit,
        );
    }

    public function isIncoming(): bool
    {
        return ! $this->from->usage->isProjected() && $this->to->usage->isProjected();
    }

    public function isOutgoing(): bool
    {
        return $this->from->usage->isProjected() && ! $this->to->usage->isProjected();
    }

    public function isInternal(): bool
    {
        return $this->from->usage->isProjected() && $this->to->usage->isProjected();
    }

    /** @return array<string, mixed> */
    public function fingerprint(): array
    {
        return [
            'variant' => $this->variant->id,
            'from' => $this->from->id,
            'to' => $this->to->id,
            'quantity' => (string) $this->quantity,
            'unit_cost' => $this->unitCost === null ? null : (string) $this->unitCost,
            'reverses' => $this->reversesId,
            'source' => $this->source ? [$this->source->getMorphClass(), $this->source->getKey()] : null,
            'reason' => $this->reason,
        ] + ($this->lot === null ? [] : ['lot' => $this->lot->id])
            + ($this->unit === null ? [] : ['unit' => $this->unit->id]);
    }
}
