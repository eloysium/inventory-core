<?php

namespace Eloysium\Inventory\Reports;

use DateTimeInterface;

/**
 * Shared report input (spec §8.6). Every field is optional; each report
 * documents which it honours.
 */
final readonly class ReportFilter
{
    /**
     * @param  list<int>  $locations  Location ids; each includes its subtree.
     * @param  list<int>  $categories  Category ids; include subcategories.
     * @param  list<int>  $products
     * @param  list<int>  $variants
     * @param  list<string>  $types  Movement type values.
     * @param  list<string>  $reasons
     */
    public function __construct(
        public ?DateTimeInterface $from = null,
        public ?DateTimeInterface $to = null,
        public ?DateTimeInterface $asOf = null,
        public array $locations = [],
        public array $categories = [],
        public array $products = [],
        public array $variants = [],
        public array $types = [],
        public array $reasons = [],
        public bool $includeTransit = true,
        public bool $includeArchived = false,
        public ?string $groupBy = null,
    ) {}
}
