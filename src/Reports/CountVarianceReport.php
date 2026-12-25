<?php

namespace Eloysium\Inventory\Reports;

use Brick\Math\BigDecimal;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockCount;
use Eloysium\Inventory\Models\StockCountLine;
use Eloysium\Inventory\Reports\Rows\CountVarianceRow;
use Eloysium\Inventory\Reports\Rows\CountVarianceTotals;
use Eloysium\Inventory\Support\Rounding;
use Illuminate\Database\Eloquent\Model;

/**
 * R7: system vs counted quantity per line of a stock count, with the
 * difference and its value as stored at posting (spec §8.6). System is what
 * was there when the line was counted, null until then; difference is null
 * before posting. One row per lot or serial for tracked
 * products. Honours `locations` and `variants`.
 */
final class CountVarianceReport
{
    /** @return ReportResult<CountVarianceRow, CountVarianceTotals> */
    public static function for(StockCount $count, ReportFilter $filter = new ReportFilter): ReportResult
    {
        $query = Inventory::model('stock_count_line', StockCountLine::class)::query()
            ->where('count_id', $count->id)
            ->when($filter->locations !== [], fn ($q) => $q->whereIn('location_id', Report::subtreeIds($filter->locations)))
            ->when($filter->variants !== [], fn ($q) => $q->whereIn('variant_id', $filter->variants))
            ->with(['variant.product.baseUnit', 'location', 'lot', 'stockUnit', 'unitLocation'])
            ->orderBy('id');

        $map = function (Model $line): CountVarianceRow {
            /** @var StockCountLine $line */
            return new CountVarianceRow(
                lineId: $line->id,
                variantId: $line->variant_id,
                sku: $line->variant->sku,
                name: $line->variant->displayName(),
                locationId: $line->location_id,
                location: $line->location->full_code,
                unit: $line->variant->product->baseUnit->code,
                expected: $line->expected_quantity,
                counted: $line->counted_quantity,
                system: $line->system_quantity,
                difference: $line->difference_quantity,
                differenceCost: $line->difference_cost,
                reason: $line->reason,
                lot: $line->lot?->code,
                serial: $line->stockUnit?->serial_number,
                serialLocation: $line->unitLocation?->full_code,
            );
        };

        $totals = function () use ($query): CountVarianceTotals {
            $lines = $counted = $matched = 0;
            $gains = $losses = BigDecimal::zero();

            foreach ($query->clone()->setEagerLoads([])->lazyById() as $line) {
                /** @var StockCountLine $line */
                $lines++;

                if ($line->difference_quantity === null) {
                    continue;
                }

                $counted++;
                $matched += BigDecimal::of($line->difference_quantity)->isZero() ? 1 : 0;
                $cost = BigDecimal::of((string) $line->difference_cost);
                $cost->isNegative() ? $losses = $losses->plus($cost) : $gains = $gains->plus($cost);
            }

            return new CountVarianceTotals(
                lines: $lines,
                counted: $counted,
                matched: $matched,
                accuracy: $counted === 0 ? null : (string) BigDecimal::of($matched * 100)->dividedBy($counted, 2, Rounding::halfUp()),
                gainsCost: (string) $gains,
                lossesCost: (string) $losses,
                netCost: (string) $gains->plus($losses),
            );
        };

        return new ReportResult($query, $map, $totals, Report::meta('count_variance', $filter) + ['count' => $count->number]);
    }
}
