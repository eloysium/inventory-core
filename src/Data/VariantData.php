<?php

namespace Eloysium\Inventory\Data;

final readonly class VariantData
{
    /**
     * @param  array<string, string>|null  $options  e.g. ['color' => 'Blue', 'size' => 'M']
     * @param  array<string, mixed>  $customFields
     */
    public function __construct(
        public ?string $sku = null,
        public ?string $name = null,
        public ?array $options = null,
        public ?string $barcode = null,
        public ?string $standardCost = null,
        public bool $isActive = true,
        public array $customFields = [],
    ) {}
}
