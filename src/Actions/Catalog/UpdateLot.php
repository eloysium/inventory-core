<?php

namespace Eloysium\Inventory\Actions\Catalog;

use DateTimeInterface;
use Eloysium\Inventory\Exceptions\InvalidLot;
use Eloysium\Inventory\Exceptions\UnknownAttribute;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Support\Lots;
use Eloysium\Inventory\Support\VariantLocks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class UpdateLot
{
    private const ALLOWED = ['code', 'manufactured_at', 'expires_at', 'custom_fields'];

    /** @param array<string, mixed> $attributes */
    public function __invoke(Lot $lot, array $attributes): Lot
    {
        foreach (array_keys($attributes) as $key) {
            if (! in_array($key, self::ALLOWED, true)) {
                throw UnknownAttribute::for('lot', (string) $key);
            }
        }

        $locked = DB::transaction(function () use ($lot, $attributes): Lot {
            // Variant before lot, as in a posting (spec §5.1). Then work on the stored
            // lot, not the given model, which may be older than someone else's edit.
            VariantLocks::acquire([$lot->variant_id]);
            $locked = Inventory::model('lot', Lot::class)::query()->whereKey($lot->id)->lockForUpdate()->firstOrFail();
            $this->fill($locked, $attributes);

            try {
                DB::transaction(fn () => $locked->save());
            } catch (UniqueConstraintViolationException) {
                throw InvalidLot::duplicateCode($locked->code, $locked->variant->sku);
            }

            return $locked;
        });

        return $lot->setRawAttributes($locked->getAttributes(), true);
    }

    /** @param array<string, mixed> $attributes */
    private function fill(Lot $lot, array $attributes): void
    {
        if (array_key_exists('code', $attributes)) {
            $lot->code = Lots::normalize(is_scalar($attributes['code']) ? (string) $attributes['code'] : '');
        }

        foreach (['manufactured_at', 'expires_at'] as $column) {
            if (array_key_exists($column, $attributes)) {
                /** @var DateTimeInterface|string|null $date */
                $date = $attributes[$column];
                $lot->setAttribute($column, Lots::date($date));
            }
        }

        if ($lot->manufactured_at !== null && $lot->expires_at !== null && $lot->expires_at->lessThan($lot->manufactured_at)) {
            throw InvalidLot::expiresBeforeManufactured($lot->code);
        }

        if ($lot->isDirty('expires_at')) {
            $lot->expiry_notified_at = null; // a new date deserves a new warning
        }

        if (is_array($attributes['custom_fields'] ?? null)) {
            /** @var array<string, mixed> $fields */
            $fields = $attributes['custom_fields'];
            $lot->setCustomFields($fields);
        }
    }
}
