<?php

namespace Eloysium\Inventory\Support;

use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Sequence;
use Illuminate\Support\Facades\DB;

/**
 * Gap-free per-key counters stored in the sequences table. The row is
 * locked for update, so concurrent callers never receive the same number.
 */
final class SequenceNumberGenerator implements NumberGenerator
{
    public function next(string $key): string
    {
        return DB::transaction(function () use ($key): string {
            $model = Inventory::model('sequence', Sequence::class);

            // Create a missing row BEFORE any FOR UPDATE. Locking a key that does
            // not exist takes a gap lock in InnoDB, and two callers both holding
            // it deadlock on their inserts. The check is a plain read, so it
            // locks nothing; the common case goes straight to the row lock.
            if (! $model::query()->where('key', $key)->exists()) {
                $defaults = (array) config("inventory.numbering.{$key}", []);

                // An upsert, not INSERT IGNORE: when another caller created the row
                // first, this waits for an exclusive lock on it. INSERT IGNORE takes
                // a shared one, and two waiters upgrading it below would deadlock.
                // Only `key` is written, so an existing counter is left as it is.
                // One rare deadlock remains: if the creating transaction rolls back
                // while several callers wait here, all but one may have to retry.
                $model::query()->upsert([
                    'key' => $key,
                    'prefix' => (string) ($defaults['prefix'] ?? ''),
                    'padding' => (int) ($defaults['padding'] ?? 6),
                    'next_value' => 1,
                ], ['key'], ['key']);
            }

            $sequence = $model::query()->where('key', $key)->lockForUpdate()->firstOrFail();

            $value = $sequence->next_value;
            $sequence->next_value = $value + 1;
            $sequence->save();

            return $sequence->prefix.str_pad((string) $value, $sequence->padding, '0', STR_PAD_LEFT);
        });
    }
}
