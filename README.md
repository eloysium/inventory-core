# eloysium/inventory-core

Headless inventory engine for Laravel: an auditable double-entry stock ledger with multi-location stock, lots & serials, FIFO/average costing, and reservations.

The package holds the inventory **domain only**: no UI. Starter apps build on it:

- `inventory-filament`: Filament admin
- `inventory-inertia-vuejs`: Inertia + Vue

The full design is in [docs/SPEC.md](docs/SPEC.md).

## Status

| Milestone | Scope | State |
|---|---|---|
| M1 Foundation | Catalog, units, locations, custom fields, model overrides | Done |
| M2 Ledger | Stock movements, levels, costing, adjustments | Done |
| M3 Documents | Transfers, stock counts, opening stock, first reports | Done |
| M4 Tracking | Lots, serials, FIFO/standard costing, expiry report | Next |
| M5 Reservations + API | Reservations, queries, HTTP API | Planned |

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- MySQL 8+, PostgreSQL 14+ (SQLite for tests)

## Installation

During development, starters load the package from a sibling folder:

```json
"repositories": [
    { "type": "path", "url": "../inventory-core", "options": { "symlink": true } }
],
"require": { "eloysium/inventory-core": "@dev" }
```

Then:

```bash
php artisan inventory:install --currency=PHP
```

This publishes `config/inventory.php`, runs migrations, seeds the system locations and units, and writes `INVENTORY_CURRENCY` to `.env`.

## Usage

Every change goes through an Action, resolved from the container:

```php
use Eloysium\Inventory\Actions\Catalog\CreateLocation;
use Eloysium\Inventory\Actions\Catalog\CreateProduct;
use Eloysium\Inventory\Data\LocationData;
use Eloysium\Inventory\Data\ProductData;
use Eloysium\Inventory\Data\ProductUnitData;
use Eloysium\Inventory\Enums\LocationType;

$product = app(CreateProduct::class)(new ProductData(
    name: 'Ballpen',
    baseUnit: 'pcs',
    units: [new ProductUnitData('box', '12')],
));

$product->defaultVariant->sku; // e.g. "SKU-00001"

$warehouse = app(CreateLocation::class)(new LocationData('WH1', 'Main warehouse', LocationType::Warehouse));
```

Batch-tracked products (enable `inventory.features.lots`) name a lot on every move. A receipt creates the lot if it's new:

```php
use Eloysium\Inventory\Actions\Stock\ReceiveStock;
use Eloysium\Inventory\Data\LotData;
use Eloysium\Inventory\Data\StockMoveData;

app(ReceiveStock::class)(new StockMoveData($variant, $warehouse, 10, '2.50', lot: new LotData('L-001', expiresAt: '2027-06-30')));
```

Serial-tracked products (enable `inventory.features.serials`) list the units on every move. A receipt registers new serial numbers, and each unit keeps its own cost, location and status:

```php
app(ReceiveStock::class)(new StockMoveData($phone, $warehouse, 2, '350', units: ['SN-001', 'SN-002']));
```

Stock counts and opening stock work per lot and per unit too. A count moves a serial found in another counted location, and refuses to post while the system has one outside them:

```php
app(RecordCount::class)($count, new CountEntryData($milk, 8, $bin, lot: 'L-001'));
app(RecordCount::class)($count, new CountEntryData($phone, 1, $bin, unit: 'SN-001')); // 1 = there, 0 = missing

app(ImportOpeningStock::class)([
    new OpeningStockRow('MILK-1L', 'WH1/A-01', 10, '2.50', lot: new LotData('L-001', expiresAt: '2027-06-30')),
    new OpeningStockRow('PHONE', 'WH1', 2, '350', units: ['SN-001', 'SN-002']),
]);
```

Actions don't authorize. Check permissions in your controller or Filament resource; the ability names are in `Eloysium\Inventory\Enums\Ability`.

## Customizing

- **Config:** `config/inventory.php` (features, table prefix, numbering, unit factors).
- **Models:** point `inventory.models.*` at your own subclasses.
- **Contracts:** bind your own `SkuGenerator`, `NumberGenerator` or `CurrentUserResolver`.
- **Custom fields:** add rows to `inv_custom_field_definitions`; values are validated on save. `CustomFields::rulesFor('product')` gives UIs the validation rules.

## Development

```bash
composer install
composer test      # Pest (SQLite in memory)
composer analyse   # Larastan level 8
```

To run the suite on MySQL or Postgres, set `DB_CONNECTION=mysql` (or `pgsql`) and the usual `DB_*` variables.
