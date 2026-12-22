<?php

use Eloysium\Inventory\Actions\Documents\CompleteStockCount;
use Eloysium\Inventory\Actions\Documents\CreateStockCount;
use Eloysium\Inventory\Actions\Documents\CreateTransfer;
use Eloysium\Inventory\Actions\Documents\PostStockCount;
use Eloysium\Inventory\Actions\Documents\ReceiveTransfer;
use Eloysium\Inventory\Actions\Documents\RecordCount;
use Eloysium\Inventory\Actions\Documents\ShipTransfer;
use Eloysium\Inventory\Actions\Documents\StartStockCount;
use Eloysium\Inventory\Data\CountEntryData;
use Eloysium\Inventory\Data\StockCountData;
use Eloysium\Inventory\Data\TransferData;
use Eloysium\Inventory\Data\TransferLineData;
use Eloysium\Inventory\Reports\CountVarianceReport;
use Eloysium\Inventory\Reports\InTransitReport;
use Eloysium\Inventory\Reports\ReportFilter;
use Eloysium\Inventory\Reports\Rows\CountVarianceRow;
use Eloysium\Inventory\Tests\Fixtures\Stock;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 09:00:00');
    $this->a = Stock::variant();
    $this->b = Stock::variant(['name' => 'Gadget']);
    $this->wh1 = Stock::location('WH1');
    $this->wh2 = Stock::location('WH2');
    $this->wh3 = Stock::location('WH3');
    Stock::receive($this->a, $this->wh1, 10, '4');
    Stock::receive($this->b, $this->wh1, 10, '3');
});

afterEach(fn () => Carbon::setTestNow());

it('reports count variance per line with totals and accuracy', function () {
    $count = app(CreateStockCount::class)(new StockCountData($this->wh1));
    app(StartStockCount::class)($count);
    app(RecordCount::class)($count, new CountEntryData($this->a, 7));
    app(RecordCount::class)($count, new CountEntryData($this->b, 10));
    app(CompleteStockCount::class)($count);
    app(PostStockCount::class)($count);

    $report = CountVarianceReport::for($count);
    $rows = $report->rows()->all();

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toBeInstanceOf(CountVarianceRow::class)
        ->and($rows[0]->sku)->toBe($this->a->sku)
        ->and($rows[0]->location)->toBe('WH1')
        ->and($rows[0]->difference)->toBe('-3.000000')
        ->and($rows[0]->differenceCost)->toBe('-12.000000');

    $totals = $report->totals();
    expect($totals->lines)->toBe(2)
        ->and($totals->matched)->toBe(1)
        ->and($totals->accuracy)->toBe('50.00')
        ->and($totals->lossesCost)->toBe('-12.000000')
        ->and($totals->netCost)->toBe('-12.000000')
        ->and($report->meta['count'])->toBe($count->number);

    expect($report->paginate(1)->items())->toHaveCount(1);
    expect(CountVarianceReport::for($count, new ReportFilter(variants: [$this->b->id]))->rows()->count())->toBe(1);
});

it('reports what is in transit, valued at the shipped cost, with age', function () {
    $toWh2 = app(CreateTransfer::class)(new TransferData($this->wh1, $this->wh2, [new TransferLineData($this->a, 4), new TransferLineData($this->b, 2)]));
    $toWh3 = app(CreateTransfer::class)(new TransferData($this->wh1, $this->wh3, [new TransferLineData($this->a, 1)]));
    app(ShipTransfer::class)($toWh2);
    app(ShipTransfer::class)($toWh3);

    Carbon::setTestNow('2026-12-04 15:00:00');
    $line = $toWh2->lines()->where('variant_id', $this->a->id)->first();
    app(ReceiveTransfer::class)($toWh2, [$line->id => 1, $toWh2->lines()->where('variant_id', $this->b->id)->value('id') => 2]);

    $report = InTransitReport::make();
    $rows = $report->rows()->keyBy(fn ($r) => $r->number.':'.$r->sku)->all();
    $short = $rows[$toWh2->number.':'.$this->a->sku];

    expect($rows)->toHaveCount(3) // the fully received line still shows: the transfer is open
        ->and($short->status)->toBe('discrepancy')
        ->and($short->outstanding)->toBe('3.000000')
        ->and($short->outstandingValue)->toBe('12.000000')
        ->and($short->ageDays)->toBe(3)
        ->and($short->from)->toBe('WH1')
        ->and($short->to)->toBe('WH2');

    expect($report->totals()->transfers)->toBe(2)
        ->and($report->totals()->outstandingValue)->toBe('16.000000');

    expect(InTransitReport::make(new ReportFilter(locations: [$this->wh3->id]))->rows()->count())->toBe(1);
});
