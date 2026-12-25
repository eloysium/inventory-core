<?php

namespace Eloysium\Inventory\Reports\Rows;

use DateTimeInterface;

final readonly class InTransitRow
{
    public function __construct(
        public int $transferId,
        public string $number,
        public string $status,
        public string $from,
        public string $to,
        public ?DateTimeInterface $shippedAt,
        public ?int $ageDays,
        public int $variantId,
        public string $sku,
        public string $name,
        public string $unit,
        public string $shipped,
        public string $received,
        public string $outstanding,
        public string $outstandingValue,
        public ?string $lot = null,
        public ?string $serial = null,
    ) {}
}
