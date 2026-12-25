<?php

namespace Eloysium\Inventory\Reports;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Eloysium\Inventory\Costing\Costs;
use Eloysium\Inventory\Enums\TransferStatus;
use Eloysium\Inventory\Inventory;
use Eloysium\Inventory\Models\StockTransferLine;
use Eloysium\Inventory\Reports\Rows\InTransitRow;
use Eloysium\Inventory\Reports\Rows\InTransitTotals;
use Eloysium\Inventory\Support\Quantity;
use Eloysium\Inventory\Support\Rounding;
use Illuminate\Database\Eloquent\Model;

/**
 * R8: transfer lines shipped but not yet settled (in_transit or
 * discrepancy), with what is outstanding, its value at the shipped cost, and
 * age since shipping. Rows reflect the transfers open now; `asOf` (default
 * now) only sets the date ages are measured to. Honours `locations` (source
 * or destination in the subtree), `products` and `variants`.
 */
final class InTransitReport
{
    /** @return ReportResult<InTransitRow, InTransitTotals> */
    public static function make(ReportFilter $filter = new ReportFilter): ReportResult
    {
        $lineModel = Inventory::model('stock_transfer_line', StockTransferLine::class);
        $lines = (new $lineModel)->getTable();
        $transfers = Inventory::table('stock_transfers');
        $movements = Inventory::table('stock_movements');
        $locationIds = $filter->locations === [] ? null : Report::subtreeIds($filter->locations);

        $query = $lineModel::query()
            ->join($transfers.' as t', 't.id', '=', $lines.'.transfer_id')
            // The ship leg of this line: its cost values what is outstanding.
            ->join($movements.' as m', function ($join) use ($lines, $lineModel) {
                $join->on('m.batch_id', '=', 't.ship_batch_id')
                    ->on('m.source_id', '=', $lines.'.id')
                    ->where('m.source_type', '=', (new $lineModel)->getMorphClass());
            })
            ->whereIn('t.status', [TransferStatus::InTransit->value, TransferStatus::Discrepancy->value])
            ->when($locationIds !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('t.from_location_id', $locationIds)->orWhereIn('t.to_location_id', $locationIds)))
            ->when($filter->variants !== [], fn ($q) => $q->whereIn($lines.'.variant_id', $filter->variants))
            ->when($filter->products !== [], fn ($q) => $q->whereHas('variant', fn ($v) => $v->whereIn('product_id', $filter->products)))
            ->select([
                $lines.'.*',
                't.number as transfer_number',
                't.status as transfer_status',
                't.from_location_id',
                't.to_location_id',
                't.shipped_at',
                'm.total_cost as ship_cost',
            ])
            ->with(['variant.product.baseUnit', 'transfer.fromLocation', 'transfer.toLocation', 'lot', 'stockUnit'])
            ->orderBy($lines.'.id');
        $asOf = $filter->asOf ? CarbonImmutable::instance($filter->asOf) : CarbonImmutable::now();

        $map = function (Model $line) use ($asOf): InTransitRow {
            /** @var StockTransferLine $line */
            $outstanding = Quantity::of($line->quantity)->minus($line->quantity_received)->minus($line->quantity_resolved);
            $shippedAt = $line->getAttribute('shipped_at') ? CarbonImmutable::parse((string) $line->getAttribute('shipped_at')) : null;

            return new InTransitRow(
                transferId: $line->transfer_id,
                number: (string) $line->getAttribute('transfer_number'),
                status: (string) $line->getAttribute('transfer_status'),
                from: $line->transfer->fromLocation->full_code,
                to: $line->transfer->toLocation->full_code,
                shippedAt: $shippedAt,
                ageDays: $shippedAt === null ? null : (int) $shippedAt->startOfDay()->diffInDays($asOf->startOfDay()),
                variantId: $line->variant_id,
                sku: $line->variant->sku,
                name: $line->variant->displayName(),
                unit: $line->variant->product->baseUnit->code,
                shipped: $line->quantity,
                received: $line->quantity_received,
                outstanding: (string) $outstanding,
                outstandingValue: (string) self::value($line, $outstanding),
                lot: $line->lot?->code,
                serial: $line->stockUnit?->serial_number,
            );
        };

        $totals = function () use ($query, $lines): InTransitTotals {
            $transferIds = [];
            $count = 0;
            $value = BigDecimal::zero();

            foreach ($query->clone()->setEagerLoads([])->lazyById(500, $lines.'.id', 'id') as $line) {
                /** @var StockTransferLine $line */
                $count++;
                $transferIds[$line->transfer_id] = true;
                $outstanding = Quantity::of($line->quantity)->minus($line->quantity_received)->minus($line->quantity_resolved);
                $value = $value->plus(self::value($line, $outstanding));
            }

            return new InTransitTotals(count($transferIds), $count, (string) $value);
        };

        return new ReportResult($query, $map, $totals, Report::meta('in_transit', $filter), $lines.'.id');
    }

    private static function value(StockTransferLine $line, Quantity $outstanding): BigDecimal
    {
        $shipCost = BigDecimal::of((string) $line->getAttribute('ship_cost'));

        return Costs::round($shipCost->multipliedBy($outstanding->toBigDecimal())->dividedBy($line->quantity, Costs::scale() + 6, Rounding::halfUp()));
    }
}
