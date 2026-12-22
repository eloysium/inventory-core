<?php

namespace Eloysium\Inventory\Data;

use Eloysium\Inventory\Enums\ProductType;
use Eloysium\Inventory\Enums\TrackingType;

final readonly class ProductData
{
    /**
     * @param  int|string  $baseUnit  Unit id or code; every quantity is stored in this unit.
     * @param  VariantData|null  $defaultVariant  Data for the default variant (SKU generated when empty).
     * @param  list<ProductUnitData>  $units  Alternative units (box, pack, ...).
     * @param  array<string, mixed>  $customFields
     */
    public function __construct(
        public string $name,
        public int|string $baseUnit,
        public ProductType $type = ProductType::Stockable,
        public TrackingType $trackingType = TrackingType::Quantity,
        public ?int $categoryId = null,
        public ?string $description = null,
        public ?VariantData $defaultVariant = null,
        public array $units = [],
        public bool $isActive = true,
        public array $customFields = [],
    ) {}
}
