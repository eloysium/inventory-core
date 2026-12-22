<?php

namespace Eloysium\Inventory\Exceptions;

use RuntimeException;

/**
 * Base class for every domain error. errorCode() is a stable string that
 * UIs can map to translated messages.
 */
abstract class InventoryException extends RuntimeException
{
    /** @var array<string, mixed> */
    protected array $context = [];

    abstract public function errorCode(): string;

    /** @return array<string, mixed> */
    public function context(): array
    {
        return $this->context;
    }

    /** @param array<string, mixed> $context */
    protected static function make(string $message, array $context = []): static
    {
        /** @phpstan-ignore new.static */
        $e = new static($message);
        $e->context = $context;

        return $e;
    }
}
