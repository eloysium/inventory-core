<?php

namespace Eloysium\Inventory\Support;

use Eloysium\Inventory\Exceptions\InvalidProduct;
use Illuminate\Support\Str;

final class Skus
{
    public const MAX_LENGTH = 64;

    /** Trimmed and upper-cased, so uniqueness behaves the same on every database. */
    public static function normalize(string $sku): string
    {
        $sku = Str::upper(trim($sku));

        if ($sku === '' || mb_strlen($sku) > self::MAX_LENGTH) {
            throw InvalidProduct::invalidCode('SKU', $sku, self::MAX_LENGTH);
        }

        return $sku;
    }

    public static function barcode(?string $barcode): ?string
    {
        if ($barcode === null || trim($barcode) === '') {
            return null;
        }

        $barcode = trim($barcode);

        if (mb_strlen($barcode) > self::MAX_LENGTH) {
            throw InvalidProduct::invalidCode('barcode', $barcode, self::MAX_LENGTH);
        }

        return $barcode;
    }
}
