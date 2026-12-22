<?php

namespace Eloysium\Inventory\Reports;

use Closure;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\LazyCollection;

/**
 * Report output (spec §8.6): streamed rows for exports, cursor pagination for
 * screens, totals and meta. Rows are readonly DTOs with decimal strings.
 *
 * @template TRow of object
 * @template TTotals of object
 */
final class ReportResult
{
    /**
     * @param  Builder<covariant Model>  $query  Ordered by a unique key.
     * @param  Closure(Model): TRow  $map
     * @param  Closure(): TTotals  $totals
     * @param  array<string, mixed>  $meta
     * @param  string  $idColumn  Unique key for keyset paging; qualify it when the query joins.
     */
    public function __construct(
        private readonly Builder $query,
        private readonly Closure $map,
        private readonly Closure $totals,
        public readonly array $meta,
        private readonly string $idColumn = 'id',
    ) {}

    /** @return LazyCollection<int, TRow> */
    public function rows(int $chunk = 500): LazyCollection
    {
        // Keyset, not offset, chunks: constant cost per chunk on large reports.
        return $this->query->clone()->lazyById($chunk, $this->idColumn, 'id')->map($this->map);
    }

    /** @return CursorPaginator<int, TRow> */
    public function paginate(int $perPage = 50, ?string $cursor = null): CursorPaginator
    {
        /** @var CursorPaginator<int, TRow> */
        return $this->query->clone()->cursorPaginate($perPage, cursor: $cursor)->through($this->map);
    }

    /** @return TTotals */
    public function totals(): object
    {
        return ($this->totals)();
    }
}
