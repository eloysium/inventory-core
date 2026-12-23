<?php

namespace Eloysium\Inventory\Support;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Exceptions\InvalidLot;
use Eloysium\Inventory\Exceptions\InvalidMovement;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\Variant;
use Illuminate\Support\Str;

/**
 * Looks lots up by model, id or code, and applies the tracking rules:
 * batch-tracked variants need a lot, all others take none.
 */
final class Lots
{
    public const MAX_LENGTH = 64;

    /** Trimmed and upper-cased, so uniqueness behaves the same on every database. */
    public static function normalize(string $code): string
    {
        $code = Str::upper(trim($code));

        if ($code === '' || mb_strlen($code) > self::MAX_LENGTH) {
            throw InvalidLot::invalidCode($code, self::MAX_LENGTH);
        }

        return $code;
    }

    /**
     * A calendar date as Y-m-d. Strings must be a real "Y-m-d" date or a full
     * ISO 8601 timestamp: loose parsing would turn 2026-02-31 into March 3
     * and "2026" into today. Moments become the date in the app's time zone.
     */
    public static function date(DateTimeInterface|string|null $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        if (is_string($date)) {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2}))?$/', $date, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw InvalidLot::invalidDate($date);
            }

            if (! isset($m[4])) {
                return $date;
            }

            try {
                $date = CarbonImmutable::parse($date);
            } catch (InvalidFormatException) {
                throw InvalidLot::invalidDate($date);
            }
        }

        return CarbonImmutable::instance($date)->setTimezone((string) config('app.timezone', 'UTC'))->toDateString();
    }

    /**
     * The lot for a line of this variant: null when it takes none.
     *
     * @param  Lot|LotData|int|string|null  $lot  Model, id, or code. LotData also checks the dates it gives.
     */
    public static function for(Variant $variant, Lot|LotData|int|string|null $lot): ?Lot
    {
        if (! self::required($variant, $lot)) {
            return null;
        }

        return self::find($variant, $lot) ?? throw InvalidLot::unknown(self::label($lot), $variant->sku);
    }

    /**
     * Whether the variant needs a lot. Throws when it needs one and none is given, or the reverse.
     *
     * @phpstan-assert-if-true !null $lot
     */
    public static function required(Variant $variant, Lot|LotData|int|string|null $lot): bool
    {
        $batch = $variant->product->tracking_type === TrackingType::Batch;

        if ($batch && $lot === null) {
            throw InvalidMovement::lotRequired($variant->sku);
        }

        if (! $batch && $lot !== null) {
            throw InvalidLot::notBatchTracked($variant->sku);
        }

        return $batch;
    }

    /** The variant's lot, or null when it has none with this id or code. */
    public static function find(Variant $variant, Lot|LotData|int|string $lot, bool $locking = false): ?Lot
    {
        if ($lot instanceof Lot) {
            return $lot->variant_id === $variant->id ? $lot : throw InvalidLot::notOfVariant($lot->code, $variant->sku);
        }

        $query = Inventory::model('lot', Lot::class)::query()->where('variant_id', $variant->id);

        $code = is_int($lot) ? null : self::normalize($lot instanceof LotData ? $lot->code : $lot);
        $found = ($code === null ? $query->whereKey($lot) : $query->where('code', $code))
            ->when($locking, fn ($q) => $q->sharedLock())->first();

        // Accent-insensitive MySQL collations match E1 to É1: not the same lot.
        if ($found !== null && $code !== null && $found->code !== $code) {
            return null;
        }

        if ($found !== null && $lot instanceof LotData) {
            self::assertSameDates($found, $lot);
        }

        return $found;
    }

    /**
     * The lot a retried request means, given the lot its first attempt used.
     * Dates are not compared: they may have been corrected since. A lot
     * renamed since can only be recognized by model or id, not its old code.
     */
    public static function replayed(Variant $variant, Lot|LotData|int|string|null $lot, ?Lot $used): ?Lot
    {
        if ($lot instanceof LotData) {
            $lot = $lot->code;
        }

        if ($lot === null || ($used !== null && is_string($lot) && self::normalize($lot) === $used->code)) {
            return $lot === null ? null : $used;
        }

        return self::find($variant, $lot);
    }

    /**
     * The product's tracking type now. ChangeTrackingType holds the variant
     * locks, so call this after taking them: a loaded model may be out of date.
     */
    public static function currentTracking(Variant $variant): TrackingType
    {
        return Inventory::model('product', Product::class)::query()->withTrashed()
            ->whereKey($variant->product_id)->sharedLock()->firstOrFail()->tracking_type;
    }

    /** A date given for an existing lot must match it: silently ignoring it would hide a wrong label. */
    private static function assertSameDates(Lot $lot, LotData $data): void
    {
        foreach (['manufactured_at' => $data->manufacturedAt, 'expires_at' => $data->expiresAt] as $column => $given) {
            $given = self::date($given);

            if ($given !== null && $given !== $lot->{$column}?->toDateString()) {
                throw InvalidLot::differs($lot->code, $column === 'expires_at' ? 'expiry date' : 'manufacturing date');
            }
        }
    }

    private static function label(Lot|LotData|int|string $lot): string
    {
        return match (true) {
            $lot instanceof Lot, $lot instanceof LotData => $lot->code,
            is_int($lot) => '#'.$lot,
            default => $lot,
        };
    }
}
