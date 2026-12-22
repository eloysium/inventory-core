<?php

namespace Eloysium\Inventory\Support;

use Eloysium\Inventory\Exceptions\InvalidLocation;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Location;
use Illuminate\Support\Str;

/**
 * Maintains the materialized full_code path of locations.
 */
final class LocationPaths
{
    public const MAX_CODE_LENGTH = 64;

    public const MAX_FULL_CODE_LENGTH = 255;

    /** Rows per page when rewriting a subtree (lowered in tests). */
    public static int $chunkSize = 500;

    /** Codes are trimmed and upper-cased so uniqueness behaves the same on every database. */
    public static function normalizeCode(string $code): string
    {
        $code = Str::upper(trim($code));

        if ($code === '' || str_contains($code, Location::PATH_SEPARATOR) || mb_strlen($code) > self::MAX_CODE_LENGTH) {
            throw InvalidLocation::codeInvalid($code);
        }

        return $code;
    }

    public static function join(?string $parentFullCode, string $code): string
    {
        return $parentFullCode === null ? $code : $parentFullCode.Location::PATH_SEPARATOR.$code;
    }

    public static function assertAvailable(string $fullCode): void
    {
        if (mb_strlen($fullCode) > self::MAX_FULL_CODE_LENGTH) {
            throw InvalidLocation::pathTooLong($fullCode, self::MAX_FULL_CODE_LENGTH);
        }

        $model = Inventory::model('location', Location::class);

        if ($model::query()->where('full_code', $fullCode)->exists()) {
            throw InvalidLocation::duplicateCode($fullCode);
        }
    }

    /**
     * Replace the full_code prefix of every descendant. The new prefix is
     * known to be unused, so the rewritten codes cannot collide.
     *
     * Pages by id (keyset), not OFFSET: rewritten rows stop matching the
     * prefix filter, so offset paging would skip rows.
     */
    public static function rewriteSubtree(Location $location, string $newFullCode): void
    {
        $oldPrefix = $location->full_code.Location::PATH_SEPARATOR;
        $newPrefix = $newFullCode.Location::PATH_SEPARATOR;

        foreach ($location->descendants()->lazyById(self::$chunkSize) as $descendant) {
            $newCode = $newPrefix.substr($descendant->full_code, strlen($oldPrefix));

            if (mb_strlen($newCode) > self::MAX_FULL_CODE_LENGTH) {
                throw InvalidLocation::pathTooLong($newCode, self::MAX_FULL_CODE_LENGTH);
            }

            $descendant->full_code = $newCode;
            $descendant->save();
        }
    }

    /**
     * Lock a location and its whole subtree for the rest of the transaction,
     * so nothing is created under it while its paths are rewritten.
     */
    public static function lockSubtree(Location $location): Location
    {
        $model = Inventory::model('location', Location::class);

        $locked = $model::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();
        $locked->descendants()->lockForUpdate()->pluck('id');

        return $locked;
    }

    /** Re-read a parent under lock and check it can take children. */
    public static function lockParent(?int $parentId, ?int $currentParentId = null): ?Location
    {
        if ($parentId === null) {
            return null;
        }

        $model = Inventory::model('location', Location::class);
        $parent = $model::query()->whereKey($parentId)->lockForUpdate()->firstOrFail();

        // Staying under the current (even archived) parent is a no-op, not a new child.
        if (! $parent->is_active && $parent->id !== $currentParentId) {
            throw InvalidLocation::inactiveParent($parent->full_code);
        }

        return $parent;
    }
}
