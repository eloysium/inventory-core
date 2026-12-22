<?php

namespace Eloysium\Inventory\Data;

final readonly class CategoryData
{
    /** @param array<string, mixed> $customFields */
    public function __construct(
        public string $name,
        public ?int $parentId = null,
        public ?string $slug = null,
        public int $sortOrder = 0,
        public array $customFields = [],
    ) {}
}
