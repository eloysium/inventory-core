<?php

namespace Eloysium\Inventory\Tests\Fixtures;

use Eloysium\Inventory\Actions\Catalog\CreateLocation;
use Eloysium\Inventory\Actions\Catalog\CreateProduct;
use Eloysium\Inventory\Actions\Stock\IssueStock;
use Eloysium\Inventory\Actions\Stock\ReceiveStock;
use Eloysium\Inventory\Actions\Stock\TransferStock;
use Eloysium\Inventory\Data\LocationData;
use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Data\PostingOptions;
use Eloysium\Inventory\Data\ProductData;
use Eloysium\Inventory\Data\StockMoveData;
use Eloysium\Inventory\Enums\LocationType;
use Eloysium\Inventory\Enums\TrackingType;
use Eloysium\Inventory\Ledger\PostedBatch;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\Lot;
use Eloysium\Inventory\Models\StockUnit;
use Eloysium\Inventory\Models\Variant;
use Eloysium\Inventory\Queries\StockQuery;

final class Stock
{
    public static function variant(array $product = []): Variant
    {
        return app(CreateProduct::class)(new ProductData(...array_merge(['name' => 'Widget', 'baseUnit' => 'pcs'], $product)))->defaultVariant;
    }

    /** A variant of a batch-tracked product; turns the lots feature on. */
    public static function batchVariant(array $product = []): Variant
    {
        config(['inventory.features.lots' => true]);

        return self::variant(['trackingType' => TrackingType::Batch] + $product);
    }

    /** A variant of a serial-tracked product; turns the serials feature on. */
    public static function serialVariant(array $product = []): Variant
    {
        config(['inventory.features.serials' => true]);

        return self::variant(['trackingType' => TrackingType::Serial] + $product);
    }

    public static function receiveUnits(Variant $v, Location $l, array $units, ?string $cost = null, PostingOptions $o = new PostingOptions): PostedBatch
    {
        return app(ReceiveStock::class)(new StockMoveData($v, $l, count($units), $cost, options: $o, units: $units));
    }

    public static function issueUnits(Variant $v, Location $l, array $units, PostingOptions $o = new PostingOptions): PostedBatch
    {
        return app(IssueStock::class)(new StockMoveData($v, $l, count($units), options: $o, units: $units));
    }

    public static function transferUnits(Variant $v, Location $from, Location $to, array $units): PostedBatch
    {
        return app(TransferStock::class)(new StockMoveData($v, $from, count($units), toLocation: $to, units: $units));
    }

    public static function unit(Variant $v, string $serial): StockUnit
    {
        return StockUnit::query()->where('variant_id', $v->id)->where('serial_number', $serial)->sole();
    }

    public static function location(string $code, ?Location $parent = null, LocationType $type = LocationType::Warehouse): Location
    {
        return app(CreateLocation::class)(new LocationData($code, $code, $type, $parent?->id));
    }

    public static function receive(Variant $v, Location $l, string|int $qty, ?string $cost = null, PostingOptions $o = new PostingOptions, Lot|LotData|int|string|null $lot = null): PostedBatch
    {
        return app(ReceiveStock::class)(new StockMoveData($v, $l, $qty, $cost, options: $o, lot: $lot));
    }

    public static function issue(Variant $v, Location $l, string|int $qty, PostingOptions $o = new PostingOptions, Lot|LotData|int|string|null $lot = null): PostedBatch
    {
        return app(IssueStock::class)(new StockMoveData($v, $l, $qty, options: $o, lot: $lot));
    }

    public static function transfer(Variant $v, Location $from, Location $to, string|int $qty, Lot|int|string|null $lot = null): PostedBatch
    {
        return app(TransferStock::class)(new StockMoveData($v, $from, $qty, toLocation: $to, lot: $lot));
    }

    public static function onHand(Variant $v, ?Location $l = null, bool $descendants = false, Lot|int|string|null $lot = null): string
    {
        $q = StockQuery::for($v);
        $lot === null || $q->forLot($lot);

        return (string) ($l ? $q->at($l)->withDescendants($descendants)->onHand() : $q->onHand());
    }
}
