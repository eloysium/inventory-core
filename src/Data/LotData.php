<?php

namespace Eloysium\Inventory\Data;

use DateTimeInterface;

final readonly class LotData
{
    /**
     * @param  string  $code  Unique per variant.
     * @param  DateTimeInterface|string|null  $manufacturedAt  A date, e.g. "2026-12-23".
     * @param  DateTimeInterface|string|null  $expiresAt  Last usable date.
     * @param  array<string, mixed>  $customFields
     */
    public function __construct(
        public string $code,
        public DateTimeInterface|string|null $manufacturedAt = null,
        public DateTimeInterface|string|null $expiresAt = null,
        public array $customFields = [],
    ) {}
}
