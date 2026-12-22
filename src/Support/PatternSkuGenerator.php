<?php

namespace Eloysium\Inventory\Support;

use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Contracts\SkuGenerator;
use Eloysium\Inventory\Exceptions\InvalidConfiguration;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\Product;
use Eloysium\Inventory\Models\Variant;
use Illuminate\Support\Str;

/**
 * Builds SKUs from config('inventory.sku.pattern'). Tokens:
 * {CATEGORY} first 3 letters of the root category slug (or the fallback),
 * {SEQ} a zero-padded counter per category code.
 */
final class PatternSkuGenerator implements SkuGenerator
{
    private const MAX_ATTEMPTS = 100;

    public function __construct(private readonly NumberGenerator $numbers) {}

    public function generate(Product $product): string
    {
        $pattern = (string) config('inventory.sku.pattern', '{CATEGORY}-{SEQ}');
        $padding = (int) config('inventory.sku.padding', 5);
        $category = $this->categoryCode($product);

        if (! str_contains($pattern, '{SEQ}')) {
            throw InvalidConfiguration::missing('inventory.sku.pattern (must contain {SEQ})');
        }

        $variant = Inventory::model('variant', Variant::class);

        // Skips numbers already taken by manually entered SKUs; bounded so a bad pattern can't spin forever.
        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $seq = $this->numbers->next('sku.'.$category);
            $seq = str_pad(ltrim($seq, '0') ?: '0', $padding, '0', STR_PAD_LEFT);
            $sku = Skus::normalize(strtr($pattern, ['{CATEGORY}' => $category, '{SEQ}' => $seq]));

            if (! $variant::withTrashed()->where('sku', $sku)->exists()) {
                return $sku;
            }
        }

        throw InvalidConfiguration::missing('inventory.sku.pattern (no free SKU after '.self::MAX_ATTEMPTS.' attempts)');
    }

    private function categoryCode(Product $product): string
    {
        $category = $product->category;

        while ($category?->parent) {
            $category = $category->parent;
        }

        $code = $category ? Str::upper(Str::substr(Str::slug($category->slug, ''), 0, 3)) : '';

        return $code !== '' ? $code : (string) config('inventory.sku.fallback_category', 'SKU');
    }
}
