<?php

namespace Eloysium\Inventory\Ledger;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Models\StockLevel;
use Eloysium\Inventory\Models\Variant;
use LogicException;

/**
 * In-memory state of a posting, built from rows locked by StockLedger.
 * Costing reads and updates it; StockLedger writes it back.
 */
final class LedgerContext
{
    /** @var array<string, BigDecimal> on hand per level key before this posting */
    private array $initialOnHand = [];

    /**
     * @param  array<int, Variant>  $variants  Locked variant rows by id.
     * @param  array<string, StockLevel>  $levels  Locked level rows by key(), "variant:location:lot".
     * @param  array<int, BigDecimal>  $variantOnHand  Total on hand per variant across projected locations.
     */
    public function __construct(
        public readonly array $variants,
        private array $levels,
        private array $variantOnHand,
    ) {
        foreach ($levels as $key => $level) {
            $this->initialOnHand[$key] = BigDecimal::of($level->on_hand);
        }
    }

    public static function key(int $variantId, int $locationId, int $lotKey): string
    {
        return $variantId.':'.$locationId.':'.$lotKey;
    }

    public function variant(int $id): Variant
    {
        return $this->variants[$id] ?? throw new LogicException("Variant {$id} was not locked for this posting.");
    }

    public function level(int $variantId, int $locationId, int $lotKey): StockLevel
    {
        return $this->levels[self::key($variantId, $locationId, $lotKey)]
            ?? throw new LogicException("Stock level {$variantId}:{$locationId}:{$lotKey} was not locked for this posting.");
    }

    public function variantOnHand(int $variantId): BigDecimal
    {
        return $this->variantOnHand[$variantId] ?? BigDecimal::zero();
    }

    /** Apply a line's quantity to the projected sides. Call after costing the line. */
    public function apply(PlannedMovement $line): void
    {
        $qty = $line->quantity->toBigDecimal();
        $variantId = $line->variant->id;

        if ($line->from->usage->isProjected()) {
            $level = $this->level($variantId, $line->from->id, $line->lotKey());
            $level->on_hand = (string) BigDecimal::of($level->on_hand)->minus($qty);
        }

        if ($line->to->usage->isProjected()) {
            $level = $this->level($variantId, $line->to->id, $line->lotKey());
            $level->on_hand = (string) BigDecimal::of($level->on_hand)->plus($qty);
        }

        if ($line->isIncoming()) {
            $this->variantOnHand[$variantId] = $this->variantOnHand($variantId)->plus($qty);
        } elseif ($line->isOutgoing()) {
            $this->variantOnHand[$variantId] = $this->variantOnHand($variantId)->minus($qty);
        }
    }

    /**
     * Levels whose on hand went down in this posting.
     *
     * @return list<StockLevel>
     */
    public function decreasedLevels(): array
    {
        $result = [];

        foreach ($this->levels as $key => $level) {
            if (BigDecimal::of($level->on_hand)->isLessThan($this->initialOnHand[$key])) {
                $result[] = $level;
            }
        }

        return $result;
    }

    /** @return array<string, StockLevel> */
    public function levels(): array
    {
        return $this->levels;
    }
}
