<?php

namespace Eloysium\Inventory\Concerns;

use Eloysium\Inventory\Exceptions\ImmutableRecord;

/**
 * Ledger rows are append-only: updates and deletes through Eloquent throw.
 */
trait Immutable
{
    public static function bootImmutable(): void
    {
        static::updating(fn ($model) => throw ImmutableRecord::for($model::class));
        static::deleting(fn ($model) => throw ImmutableRecord::for($model::class));
    }
}
