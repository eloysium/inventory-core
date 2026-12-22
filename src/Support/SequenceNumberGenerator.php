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

            // Lock first. Running INSERT IGNORE on every call would take a shared
            // lock on the existing row in InnoDB, and two callers upgrading to
            // exclusive locks would deadlock.
            $sequence = $model::query()->where('key', $key)->lockForUpdate()->first();

            if ($sequence === null) {
                $defaults = (array) config("inventory.numbering.{$key}", []);

                $model::query()->insertOrIgnore([
                    'key' => $key,
                    'prefix' => (string) ($defaults['prefix'] ?? ''),
                    'padding' => (int) ($defaults['padding'] ?? 6),
                    'next_value' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $sequence = $model::query()->where('key', $key)->lockForUpdate()->firstOrFail();
            }

            $value = $sequence->next_value;
            $sequence->next_value = $value + 1;
            $sequence->save();

            return $sequence->prefix.str_pad((string) $value, $sequence->padding, '0', STR_PAD_LEFT);
        });
    }
}
