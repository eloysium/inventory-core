<?php

namespace Eloysium\Inventory\Support;

use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\Exception\MathException;
use Brick\Math\Exception\RoundingNecessaryException;
use Eloysium\Inventory\Exceptions\InvalidQuantity;
use JsonSerializable;
use Stringable;

/**
 * Immutable exact-decimal quantity, always in a product's base unit.
 * Stored with SCALE decimal places (DECIMAL(20,6) columns). Never uses floats.
 */
final class Quantity implements JsonSerializable, Stringable
{
    public const SCALE = 6;

    private function __construct(private readonly BigDecimal $value) {}

    public static function of(self|BigNumber|int|string|float $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (is_float($value)) {
            throw InvalidQuantity::floatGiven();
        }

        try {
            $decimal = BigDecimal::of($value);
        } catch (MathException) {
            throw InvalidQuantity::notNumeric((string) $value);
        }

        try {
            return new self($decimal->toScale(self::SCALE));
        } catch (RoundingNecessaryException) {
            throw InvalidQuantity::tooPrecise((string) $value, self::SCALE);
        }
    }

    public static function zero(): self
    {
        return self::of(0);
    }

    public function plus(self|int|string $other): self
    {
        return new self($this->value->plus(self::of($other)->value));
    }

    public function minus(self|int|string $other): self
    {
        return new self($this->value->minus(self::of($other)->value));
    }

    /** Multiply by an exact factor (e.g. a unit conversion factor). */
    public function multipliedBy(BigNumber|int|string $factor): self
    {
        return self::fromExact($this->value->multipliedBy($factor));
    }

    /** Divide by a factor, rounding half-up to SCALE decimal places. */
    public function dividedBy(BigNumber|int|string $divisor): self
    {
        return new self($this->value->dividedBy($divisor, self::SCALE, Rounding::halfUp()));
    }

    /** Throws when the value needs more than $places decimal places. */
    public function assertPrecision(int $places): self
    {
        if ($places < 0) {
            throw new \InvalidArgumentException('Precision cannot be negative.');
        }

        try {
            $this->value->toScale($places);
        } catch (RoundingNecessaryException) {
            throw InvalidQuantity::tooPrecise((string) $this, $places);
        }

        return $this;
    }

    public function assertPositive(): self
    {
        if (! $this->isPositive()) {
            throw InvalidQuantity::notPositive((string) $this);
        }

        return $this;
    }

    public function compareTo(self|int|string $other): int
    {
        return $this->value->compareTo(self::of($other)->value);
    }

    public function isEqualTo(self|int|string $other): bool
    {
        return $this->compareTo($other) === 0;
    }

    public function isPositive(): bool
    {
        return $this->value->isGreaterThan(0);
    }

    public function isNegative(): bool
    {
        return $this->value->isNegative();
    }

    public function isZero(): bool
    {
        return $this->value->isZero();
    }

    public function negated(): self
    {
        return new self($this->value->negated());
    }

    public function toBigDecimal(): BigDecimal
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return (string) $this->value;
    }

    public function jsonSerialize(): string
    {
        return (string) $this->value;
    }

    private static function fromExact(BigDecimal $value): self
    {
        try {
            return new self($value->toScale(self::SCALE));
        } catch (RoundingNecessaryException) {
            throw InvalidQuantity::tooPrecise((string) $value, self::SCALE);
        }
    }
}
