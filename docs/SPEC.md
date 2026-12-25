# inventory-core — Specification

Status: **Draft v0.4** (M4 design settled) · 2026-12-23

`inventory-core` is a UI-agnostic Laravel package. It holds the inventory domain: catalog, locations, stock ledger, costing, reservations and the Actions that change stock. Two starter apps sit on top of it, each in its own repo:

- `inventory-filament`: Filament admin UI
- `inventory-inertia-vue`: Inertia + Vue UI

Each client project installs one starter (one install per client, single-tenant).

---

## 1. Goals and non-goals

### Goals
1. One correct, auditable stock engine that retail, warehouse and asset projects can all share.
2. No dependency on any UI. A starter can build any interface on top of the core's Actions, events and API resources.
3. Customization without forking: config, swappable contracts, model overrides, custom fields and events.
4. Safe under concurrent use: no lost updates, no negative stock unless a project allows it, and idempotent writes.

### Non-goals (for this package)
- UI of any kind: no Blade views, Filament resources or Vue components.
- Accounting/GL, POS, e-commerce sync, multi-currency costing.
- Multi-tenancy. There is one install per client.
- Purchasing, sales and asset assignment documents. These are separate module specs, built on the hooks in §11.
- Sales and purchasing analytics (revenue, margin, supplier performance, ABC by sales value). They need prices and partners that core doesn't store; modules add them on top of the §8.6 reports.

---

## 2. Design principles

| # | Principle | Consequence |
|---|---|---|
| P1 | **The ledger is the source of truth** | Stock changes only by appending `stock_movements`. Rows are never updated or deleted, and mistakes are corrected with reversals. |
| P2 | **Double-entry movements** | Every movement moves a quantity *from* one location *to* another. Suppliers, customers, adjustments and transit are virtual locations, so on-hand stock at any location is "in minus out". |
| P3 | **Actions are the only write path** | UI, API, imports and modules all call the same Action classes. Nothing writes to `stock_movements` or `stock_levels` directly. |
| P4 | **Cached balances, rebuildable** | `stock_levels` is a projection of the ledger, updated in the same transaction as each movement. It can always be rebuilt from the ledger. |
| P5 | **Quantities in base units, exact decimals** | Stored as `DECIMAL(20,6)` in the product's base unit. Arithmetic uses `brick/math`, never floats. |
| P6 | **Small dependency surface** | Requires only `illuminate/*` and `brick/math`. Everything else (permissions, activity log, settings) is the starter's choice. |

---

## 3. Package identity and requirements

| Item | Value |
|---|---|
| Composer name | `eloysium/inventory-core` |
| Root namespace | `Eloysium\Inventory` |
| PHP | `^8.3` |
| Laravel | The latest two majors (`^12.0 \|\| ^13.0` at time of writing; confirm at scaffold time) |
| Databases | MySQL 8+, PostgreSQL 14+, SQLite (tests only) |
| Runtime deps | `laravel/framework` (the package uses application helpers such as `config()` and `event()`), `brick/math` `>=0.14 <2.0` (Laravel 12 caps it below 0.15; its RoundingMode case names changed in 1.0, so code resolves them through `Support\Rounding`) |
| Dev deps | `orchestra/testbench`, `pestphp/pest`, `pestphp/pest-plugin-arch`, `larastan/larastan` |

---

## 4. Domain model

### 4.1 Entity overview

```
Category ──< Product ──< Variant (the stockable item, "SKU")
                │            │
                │            ├──< ProductUnit (UoM conversions)
                │            ├──< Lot           (if batch-tracked)
                │            ├──< StockUnit     (if serial-tracked)
                │            └──< ReorderRule (per location)
                │
Location (tree: warehouse › zone › bin, plus virtual locations)
                │
StockMovement (ledger) ──> StockLevel (projection per variant × location × lot)
                │
                └── source (morph: Adjustment, Transfer, StockCount, PurchaseReceipt*, Shipment* …)

StockReservation (soft holds against available stock)
CostLayer        (FIFO layers, when the FIFO costing method is active)
CustomFieldDefinition (per entity type)
```
\* defined by modules, not by core.

### 4.2 Tracking types

Each product sets `tracking_type`, and its variants inherit it:

| Type | Use case | Movement rules |
|---|---|---|
| `quantity` | Retail, consumables | Any positive quantity. No lot or serial. |
| `batch` | Food, pharma, chemicals | Every movement needs a `lot_id`. A lot may carry an `expires_at`. |
| `serial` | Assets, electronics | Every movement moves exactly 1 base unit and needs a `stock_unit_id`. A unit's location and status follow its movements. |

`batch` and `serial` must be enabled in config (`features.lots`, `features.serials`). A product's tracking type **cannot change once it has movements**.

### 4.3 Tables

Conventions:
- Every table name gets `config('inventory.table_prefix')` (default `inv_`, so tables never clash with an app's own `products` or `categories`).
- Primary keys are `bigIncrements`. Entities shown to users or the API also get a `ulid` column (unique).
- `timestamps()` on all mutable tables. Soft deletes on catalog entities only.
- Each catalog entity has a `custom_fields` JSON column (§9.4).

#### `categories`
| Column | Type | Notes |
|---|---|---|
| id, ulid | | |
| parent_id | fk nullable → categories | Tree. Max depth set in config (default 5). |
| name | string | |
| slug | string unique | |
| sort_order | int default 0 | |
| custom_fields | json nullable | |

#### `units_of_measure`
| Column | Type | Notes |
|---|---|---|
| id | | |
| code | string unique | `pcs`, `kg`, `box`, `l` |
| name | string | |
| dimension | enum `count, mass, volume, length, area, time` | Conversions are only allowed within one dimension. |
| precision | tinyint | Decimal places allowed (`pcs` = 0, `kg` = 3). |

#### `products`
| Column | Type | Notes |
|---|---|---|
| id, ulid | | |
| category_id | fk nullable | |
| name | string | |
| description | text nullable | |
| type | enum `stockable, consumable, service` | Only `stockable` products ever touch the ledger. `consumable` and `service` products exist in the catalog (for documents in modules) but are rejected by every stock Action. |
| default_variant_id | fk nullable → variants | The default variant. Kept as a column because a portable "exactly one default" index isn't possible on MySQL. Set by `CreateProduct`. |
| tracking_type | enum `quantity, batch, serial` | §4.2 |
| base_unit_id | fk → units_of_measure | Every quantity is stored in this unit. |
| is_active | bool | |
| custom_fields | json nullable | |
| deleted_at | | |

#### `variants`
Every product has **at least one** variant. A simple product has one default variant. Stock always references a variant.

| Column | Type | Notes |
|---|---|---|
| id, ulid | | |
| product_id | fk | |
| sku | string unique | Generated by `SkuGenerator` if left empty. |
| barcode | string nullable, indexed | Not unique (supplier barcodes can collide); a lookup returns a list. |
| name | string nullable | e.g. "Blue / M"; falls back to the product name. |
| options | json nullable | `{"color":"Blue","size":"M"}` |
| is_active | bool | |
| standard_cost | decimal(20,6) nullable | Used by the `standard` costing method. |
| average_cost | decimal(20,6) default 0 | Maintained by `weighted_average` with `costing.scope = global`. With location scope the average lives on `stock_levels.average_cost`. |
| weight, length, width, height | decimal nullable | |
| custom_fields | json nullable | |
| deleted_at | | |

#### `product_units`: alternative units per product
| Column | Type | Notes |
|---|---|---|
| product_id | fk | |
| unit_id | fk → units_of_measure | |
| factor | decimal(20,6) | Number of base units in 1 of this unit (box = 12 pcs). |
| is_purchase_default, is_sales_default | bool | |
| unique | (product_id, unit_id) | |

Cross-dimension units (1 box = 12 pcs) are declared per product here. Same-dimension conversions (g ↔ kg) come from a fixed table in config.

#### `locations`
A single tree holds both physical and virtual locations.

| Column | Type | Notes |
|---|---|---|
| id, ulid | | |
| parent_id | fk nullable | |
| type | enum `warehouse, zone, bin, virtual` | |
| usage | enum `internal, supplier, customer, adjustment, transit, production, scrap` | `internal` = physical stock that counts as on hand. |
| code | string | Trimmed and upper-cased, so uniqueness behaves the same on every database. May not contain `/`. |
| full_code | string unique | Materialized path, e.g. `WH1/A/01-03`. |
| name | string | |
| is_stockable | bool | Whether stock can sit directly here. Default true for bins and warehouses without children. |
| is_active | bool | |
| is_system | bool | Set on the seeded virtual locations; they cannot be updated, moved or archived. |
| custom_fields | json nullable | |

The installer seeds these **system virtual locations** (no parent): `Suppliers`, `Customers`, `Inventory Adjustment`, `Scrap`, `Transit`. They are looked up by `usage`, never by id.

#### `lots`: when `features.lots` is enabled
| Column | Type | Notes |
|---|---|---|
| id, ulid | | |
| variant_id | fk | |
| code | string | Unique per variant. |
| manufactured_at, expires_at | date nullable | `expires_at` is indexed. A lot is usable through that date, inclusive. |
| expiry_notified_at | datetime nullable | Set when `LotExpiringSoon` fired, so it fires once per lot. |
| custom_fields | json nullable | |

#### `stock_units`: when `features.serials` is enabled
| Column | Type | Notes |
|---|---|---|
| id, ulid | | |
| variant_id | fk | |
| serial_number | string(64) | Unique per variant. Trimmed and upper-cased. |
| lot_id | fk nullable | Informational in v1: serial movements and levels carry no lot, and an expired lot doesn't block an issue. `CreateLot` accepts serial products for this. |
| location_id | fk nullable | Current location, kept in sync by the ledger: also the virtual one a unit left to (Customers, Scrap). Null when never received, or when its inbound movement was reversed. |
| status | enum `registered, in_stock, reserved, in_transit, issued, scrapped, written_off` | Kept in sync by the ledger and reservations. The destination decides: internal → `in_stock`, transit → `in_transit`, customer or production → `issued`, scrap → `scrapped`, adjustment → `written_off`, supplier → `registered`. `registered` also means never received, or that the inbound movement was reversed. |
| unit_cost | decimal(20,6) nullable | Actual cost of this unit, fixed when it is received (§6). Null when it was never received, or the inbound movement was reversed. |
| last_movement_id | bigint nullable | The unit's newest movement, reversals included; kept in sync by the ledger. No foreign key, as `stock_movements` refers to this table. |
| custom_fields | json nullable | Assets module data such as warranty and purchase date. |

#### `stock_movement_batches`: one row per posting
| Column | Type | Notes |
|---|---|---|
| id | bigIncrements | |
| ulid | ulid unique | |
| idempotency_key | string nullable, unique | Nullable unique works on MySQL and Postgres. |
| payload_hash | char(64) nullable | sha256 of the normalized request. Reusing a key with a **different** hash throws `IdempotencyKeyConflict`. |
| type | string | Movement type of the batch. |
| source_type, source_id | morph nullable | |
| reverses_batch_id | fk nullable unique → stock_movement_batches | The unique index ensures a batch can be reversed only once. |
| created_by | unsignedBigInteger nullable | |
| created_at | timestamp | |

#### `stock_movements`: the ledger (append-only)
| Column | Type | Notes |
|---|---|---|
| id | bigIncrements | |
| ulid | ulid unique | |
| batch_id | fk → stock_movement_batches, indexed | Groups the movements one Action created (e.g. a transfer posting = N lines). |
| type | string (enum `MovementType`) | `receipt, issue, transfer, adjustment, count, scrap, reversal, opening`, plus types that modules register. |
| variant_id | fk | |
| from_location_id | fk → locations | |
| to_location_id | fk → locations | Must differ from `from_location_id`. |
| quantity | decimal(20,6) | Always **> 0**, in base units. |
| lot_id | fk nullable | |
| stock_unit_id | fk nullable | |
| total_cost | decimal(24,6) | **Authoritative** cost of the line, set by `CostingMethod`. Valuation sums this column. |
| unit_cost | decimal(20,6) | `total_cost / quantity`, derived and stored for display only. |
| source_type, source_id | morph nullable | The document line that caused the movement. |
| reverses_id | fk nullable **unique** → stock_movements | Set on reversal rows; unique, so a line is reversed only once. |
| reason | string nullable | Reason code (§9.5). |
| notes | text nullable | |
| meta | json nullable | |
| occurred_at | datetime | Business time (can be backdated per config). |
| created_by | string(64) nullable | User id as a string (works for integer and UUID keys); no FK, so core doesn't assume a users table. |
| created_at | timestamp | **No `updated_at`.** |

Indexes: `(variant_id, occurred_at)`, `(from_location_id)`, `(to_location_id)`, `(source_type, source_id)`, `(lot_id)`, `(stock_unit_id)`.

The `StockMovement` model throws on `update()`/`delete()`. The integrity check (§10) detects **drift between the ledger and the projection**. It does not detect direct SQL edits to the ledger itself; preventing those is a database-permissions concern (optionally a DB trigger, out of scope for v1).

#### `stock_levels`: projection
| Column | Type | Notes |
|---|---|---|
| id | | |
| variant_id | fk | |
| location_id | fk | Projected locations: usage `internal` **and `transit`**. Supplier, customer, adjustment, scrap and production locations are not projected. |
| lot_id | fk nullable | Plain FK with `RESTRICT` (lots with stock can't be deleted). |
| lot_key | unsignedBigInteger, default 0 | Set by the application to `lot_id ?? 0`, not a generated column. This avoids MySQL's limits on FKs under stored generated columns. |
| on_hand | decimal(20,6) | Sum of movements in, minus movements out. |
| reserved | decimal(20,6) default 0 | Sum of active reservations. |
| average_cost | decimal(20,6) nullable | Only used by `weighted_average` with `costing.scope = location`. |
| unique | (variant_id, location_id, lot_key) | |

`available = on_hand − reserved` is computed, not stored. Transit rows count toward total stock and valuation, but never toward `available`. Totals at warehouse level are aggregated by querying descendants through `full_code LIKE 'WH1/%' ESCAPE '!'`. The explicit escape is needed because SQLite has no default and `_` is common in codes.

#### `stock_reservations`
| Column | Type | Notes |
|---|---|---|
| id, ulid | | |
| variant_id, location_id, lot_id?, stock_unit_id? | | `location_id` must be a stockable internal location. `lot_id` is **required** for batch products, and `stock_unit_id` for serial products. |
| quantity | decimal(20,6) | |
| reservable_type, reservable_id | morph | e.g. a sales order line (module). |
| status | enum `active, fulfilled, released, expired` | |
| expires_at | datetime nullable | Swept by a scheduled command. |

#### `cost_layers`: only with the FIFO costing method
| Column | Type | Notes |
|---|---|---|
| id | | |
| variant_id, location_id?, lot_id? | | The layer's scope: the variant, plus the lot for batch products, plus the location when `costing.scope = location`. |
| receipt_movement_id | fk nullable → stock_movements | The movement that created the layer; null on seeded layers. |
| quantity_received, quantity_remaining | decimal(20,6) | Never negative. |
| cost_received, cost_remaining | decimal(24,6) | **Authoritative.** The last slice takes whatever cost remains, so 10.00 over 3 units adds up exactly. |
| unit_cost | decimal(20,6) | Display only. |
| received_at | datetime | |

#### `cost_layer_consumptions`
One row per slice a movement took from a layer: `layer_id, movement_id, quantity, cost`. Reversals use it to restore exactly what was taken.

#### `cost_layer_seeds`
The FIFO baseline, one row per scope: `seed_movement_id` (the newest movement when seeded), the quantity and cost seeded, and `last_movement_id` (the variant's newest movement posted under FIFO). `inventory:init-cost-layers` writes one for every variant with movements, even with no stock left; a variant's first FIFO posting writes an empty one.

#### `reorder_rules`
| Column | Type | Notes |
|---|---|---|
| variant_id, location_id | fk | Unique pair. The location is usually a warehouse, and its descendants are aggregated. |
| min_quantity | decimal | When `available ≤ min`, `StockBelowReorderPoint` fires. |
| max_quantity | decimal nullable | Suggested reorder quantity = max − available. |

#### `stock_adjustments` + `stock_adjustment_lines`
A document holding one or more corrections. It moves through `draft → posted → reversed`, or `draft → cancelled`.
- Header: `ulid, number, location_id, reason, notes, status, posted_at, posted_by, custom_fields`
- Line: `variant_id, lot_id?, stock_unit_id?, quantity_delta (signed), unit_cost?`. A serial line is one unit, ±1.
- Posting creates movements between the location and the virtual `Inventory Adjustment` location.

#### `stock_transfers` + `stock_transfer_lines`
States: `draft → in_transit → received → reversed`, `in_transit → discrepancy → received`, or `draft → cancelled`.
- Header: `ulid, number, from_location_id, to_location_id, status, ship_batch_id, receive_batch_id, shipped_at, received_at, notes, custom_fields`
- Line: `variant_id, lot_id?, stock_unit_id?, quantity, quantity_received, quantity_resolved`
- `config('inventory.transfers.two_step')`:
  - **true**: *ship* moves stock from the source to `Transit`, and *receive* moves it from `Transit` to the destination. Transit is projected, so stock in transit stays visible and valued. A short receipt sets the status to `discrepancy`. `ResolveTransferDiscrepancy` then moves the remainder either back to the source ("return") or to `Inventory Adjustment` ("loss", with a reason), after which the status becomes `received`.
  - **false**: posting moves stock directly from source to destination (a single batch).
- **Reversal:** a `received` transfer is reversed by reversing the receive and resolve batches first, then the ship batch. An `in_transit` transfer is cancelled by reversing the ship batch.

#### `stock_counts` + `stock_count_lines` (milestone M3)
A stocktake or cycle count. States: `draft → counting → review → posted`.
- Each line records `counted_quantity`, `counted_at` and `system_quantity`: what the system had at the moment `RecordCount` saved the line, read under the variant lock. At **posting**, the difference is `counted − system`. Movements before or after the item was counted therefore don't distort the result, whatever happens in between. An uncounted line that `zeroUncounted` treats as zero is compared with the stock at posting time.
- `expected_quantity` is shown during review for information only.
- Optional `freeze_location` blocks movements at the counted locations while the count is `counting` (enforced by a built-in `MovementGuard`).
- Posting creates `count`-type movements for the differences only, using the same adjustment locations; misplaced serials move directly between two physical locations.
- Batch products are counted per lot and serial products per unit, so a line is unique per (count, variant, location, lot, unit). A serial line's quantity is 1 (there) or 0 (missing). Found stock needs an existing lot or a registered serial: `RecordCount` creates neither.
- **A serial found where the system doesn't have it:** if its recorded location is inside the counted subtree, posting moves it there with an internal `count` movement, and its old location shows no loss. If its recorded location is outside the subtree (or in transit), the line is flagged (`unit_location_id` holds where the system had the unit when it was counted; R7 shows it) and posting is refused, naming every such serial, until the unit is transferred. A unit recorded at a non-projected location (sold, scrapped, written off) or at none is a normal gain. Serial lines are compared with where the unit was when it was counted, like quantities; a unit that has moved since (`stock_units.last_movement_id` differs from the line's `unit_movement_id`) is left where it is.
- **Variance of a misplaced serial:** the line where it was found stores a difference of +1, and its old line −1 if it was counted as missing there, both at zero cost, since no value was gained or lost. A unit is in one place, so recording it as found returns an earlier "found" line of the same count to uncounted. `zeroUncounted` skips the uncounted lines of units found elsewhere, so a misplaced unit can show +1 with no matching −1: use the cost, not the sum of quantity differences, as the net result of a count.

#### `custom_field_definitions`
| Column | Type | Notes |
|---|---|---|
| entity | string | Morph alias: `product`, `variant`, `location`, `lot`, `stock_unit`, `category`, or a module entity. |
| key | string | Unique per entity. |
| label | string | |
| type | enum `text, textarea, number, decimal, boolean, date, select, multiselect, url, email` | |
| options | json nullable | For select types. |
| rules | json nullable | Laravel validation rules. |
| is_required, is_filterable, is_visible_in_list | bool | Hints for the UI. |
| sort_order | int | |

#### Document numbering: `sequences`
| Column | Notes |
|---|---|
| key (unique), prefix, next_value, padding | e.g. `adjustment` → `ADJ-000123`. Incremented under a row lock. Format can be overridden with the `NumberGenerator` contract. |

---

## 5. Stock engine

### 5.1 `StockLedger` service (internal)
Every Action ends in one call:

```php
StockLedger::post(MovementBatch $batch): PostedBatch
```

Inside **one database transaction**, it:
1. Validates each line against the invariants (§5.3).
2. Inserts the `stock_movement_batches` row, before any stock lock. A concurrent request with the same idempotency key blocks on the unique index; when the first commits, the second rolls back, loads the existing batch (with a shared-lock read) and returns it when `payload_hash` matches, or throws `IdempotencyKeyConflict` when it doesn't. This handles concurrent duplicates without a race, and a duplicate never fails a stock check the original passed.
3. Acquires row locks (`SELECT … FOR UPDATE`) in this **fixed global order** to avoid deadlocks and lost updates:
   1. `variants` rows, ascending `id`. This protects `average_cost` and the variant's cross-location totals used by costing.
   2. `stock_levels` rows: every row of the locked variants, ascending `(variant_id, location_id, lot_key)`. Missing rows the batch needs are inserted (ignoring existing ones) **before** any `FOR UPDATE` on the table, then all are locked. Selecting first would take next-key gap locks, and two postings creating rows for different variants in the same gap would deadlock on their inserts; the shared locks the insert takes on existing rows cannot be contended, because the variant lock is already held. Locking every row makes the variant's on-hand total a current read (a plain `SELECT` would read the snapshot under MySQL REPEATABLE READ); it is summed in PHP because Postgres forbids `FOR UPDATE` with aggregates.
   3. Projected destination `locations`, ascending `id`, with a **shared** lock (`FOR SHARE`), re-checking that each still accepts stock. `ArchiveLocation` locks the location `FOR UPDATE` before checking for stock, so an archive and a receipt into the same location serialize.
      The variants' `products` are re-read with a shared lock right after the variants, because the tracking type or active flag may have changed; `ChangeTrackingType` and deactivation hold the variant locks. Issues of batch products then read their `lots` with a shared lock, ascending `id`, to check the current expiry date.
   4. `cost_layers` (FIFO only), ascending `(received_at, id)` within each scope. The variant lock already serializes all writers of a variant's layers, so this lock only provides a current read. To avoid gap deadlocks, a variant with no layer rows first gets an empty placeholder row, and the rows are locked through a `(variant_id, id)` index and sorted in PHP; new layers then always go in at the end of the variant's own range.
   5. `stock_units` (serial only), ascending `id`.
   6. `stock_reservations` being netted or fulfilled, ascending `id`.

   Before calling `StockLedger`, Actions lock the rows they own in the order **source document, then counts freezing the locations involved (shared), then movement batch** (e.g. `PostAdjustment` locks the adjustment; `ReverseMovementBatch` locks the source document, then the original batch).

   Inserting a row that references a variant (a document line, lot or serial) takes a shared foreign key lock on that variant. An Action that inserts such rows first locks **all** the variants involved, ascending `id` (`Support\VariantLocks`), after locking any freezing counts (`StockCountFreezeGuard::lockFreezes`) and taking its document number. An Action that posts several batches in one transaction, such as `ReverseTransfer`, does the same for all of them up front; otherwise its insert order deadlocks with a posting.

   `RecordCount` locks its count, the variant, then reads the level or unit with a shared lock. `PostStockCount` first saves the new status (its index entry can fall in a gap held by the freeze check of a posting that waits for our variants), then locks the freezing counts for **all** the lines it may move (lines that match move nothing and lock nothing), their variants, and reads levels and units with shared locks before it calls the ledger. Neither locks a range of `stock_movements`: that can block every other posting. On MySQL the freeze check locks the count's entry in the `(status, freeze_location)` index and then its row, so `CompleteStockCount` and `CancelStockCount` take a freezing count's index entry before its row too. Cancelling still deadlocks with postings that wait for the count, because its new index entry goes in the gap where they queue; the posting is rolled back. The Actions on both sides retry; a posting inside a caller's transaction leaves that to the caller.

   A document's lines are read with a plain `SELECT` in the Action's own transaction: the document row is locked first, so the read is current. Inside a caller's transaction, whose snapshot may be older, they are read with a shared lock. On MySQL that also locks the index gap where new documents insert their lines, so it can deadlock with an Action creating one. The movements of a transfer's ship leg never change once committed, so they are read plainly first, and with a shared lock only when the snapshot is too old to have them. If that leg is the newest batch, the lock blocks other postings on MySQL until the caller's transaction ends, and can deadlock with one.

   The freeze check does not see a `StartStockCount` still in flight on Postgres (MySQL waits for it), so a posting that overlaps the start of a freezing count may commit just after it. The count stays correct: `RecordCount` notes the system quantity under the variant lock, whether or not the location is frozen.

   Any code that locks these tables (reservations, counts, modules) must follow the same order. Several postings inside one caller transaction can still deadlock on index gaps, so callers that group postings should retry on deadlock (SQLSTATE 40001). When `StockLedger` owns the outermost transaction, it retries deadlocks and serialization failures (3 attempts); inside a caller's transaction they propagate to the caller.
4. Calls `CostingMethod` to compute `total_cost` for each line (§6).
5. Inserts the `stock_movements` rows.
6. Applies the deltas to `stock_levels`, and updates `stock_units` location, status, cost and last movement for serial items.
7. After commit, dispatches events (`StockMoved` per batch, plus threshold events).

### 5.2 Movement types and default routes

| Type | From → To | Created by |
|---|---|---|
| `opening` | Inventory Adjustment → internal | `ImportOpeningStock` |
| `receipt` | Suppliers → internal | `ReceiveStock` (modules: purchase receipts) |
| `issue` | internal → Customers | `IssueStock` (modules: shipments) |
| `transfer` | internal → internal, or via Transit | `TransferStock`, `ShipTransfer`/`ReceiveTransfer` |
| `adjustment` | internal ↔ Inventory Adjustment | `PostAdjustment`, `AdjustStock` |
| `count` | internal ↔ Inventory Adjustment, or internal → internal for a misplaced serial | `PostStockCount` |
| `scrap` | internal → Scrap | `ScrapStock` |
| `reversal` | the original route, swapped | `ReverseMovementBatch` |

Modules can register new types through `MovementTypeRegistry::register('production', ...)`, defining which location usages are allowed on each side.

### 5.3 Invariants (each one is enforced and tested)
1. `quantity > 0`, and `from_location_id ≠ to_location_id`.
2. The variant's product is `stockable` and active (`consumable` and `service` products are rejected).
3. Quantity precision does not exceed the base unit's `precision`.
4. `batch` products need `lot_id`, and the lot belongs to the variant. **Issuing** an expired lot is blocked unless `lots.allow_expired_issue` is true; the business date of `occurred_at` is compared with `expires_at`, inclusive. Scrap, adjustment, count, transfer and reversal stay allowed, so expired stock can always be cleared.
5. `serial` products need `stock_unit_id` and quantity = 1. The unit's current location must equal `from_location_id`. When the source is a virtual `supplier` or `adjustment` location, the unit's `location_id` must be null or a non-projected location, so a unit already in stock can't be received twice. A reversal is stricter: the unit must still be where the original line left it (or nowhere), and it is refused while a later movement of that unit still stands (was not reversed itself): a unit's movements are undone newest first. So undoing an old write-off, or the first of two sales, can't restock a unit sold since. Allowing negative stock changes none of this. A unit with `status = reserved` can move only between internal locations (its reservation moves with it), or be issued through the reservation that holds it.
6. **No negative stock**: after the move, `on_hand` at an internal source location must stay ≥ 0, unless `stock.allow_negative` is true. If `stock.enforce_available` is true, the move also may not reduce stock below `reserved − (quantity of reservations fulfilled by this same batch)`. Actions pass `reservationIds` so an issue is never blocked by its own reservation.
7. A move must not **enter** a non-stockable or inactive internal location. Leaving an inactive location is allowed, so stock can be cleared out before archiving.
8. Over the whole ledger, Σ(in) − Σ(out) per (variant, projected location, lot) equals `stock_levels.on_hand`. Projected locations are those with `internal` or `transit` usage. This is checked by `inventory:check-integrity`.

### 5.4 Reversals
`ReverseMovementBatch(batchId, reason)` creates a new batch with `reverses_batch_id` set, holding mirrored `reversal` movements with `reverses_id` set. Lines are reversed last to first, since a line may have used stock an earlier line brought in. Each reversal line takes **the original line's `total_cost`**, not the current cost (one exception for FIFO seeding, §6.1). Unique indexes on both columns guarantee one reversal per batch and per line. Reversal goes through the same invariants: reversing a receipt whose stock was already issued fails with `InsufficientStock`, unless negative stock is allowed. Reversing a document's batches sets the document's status to `reversed` (see each document's state machine for order). When the batch came from a document (`StockDocument`), `ReverseMovementBatch` locks the document first and calls `assertReversible()`, so a document can refuse single-batch reversal (transfers do). The original rows are never touched.

### 5.5 Backdating
`occurred_at` defaults to now. With `stock.allow_backdating` enabled, it can be set to an earlier date, but never before `stock.lock_date` (a closing date for inventory periods). Balances stay correct because they are order-independent sums. Costing does not recompute retroactively in v1, so the docs must state that backdating affects quantities but not historical costs.

---

## 6. Costing

```php
interface CostingMethod {
    /** Returns the line's total cost and updates averages/layers in the context.
     *  Called under the locks of §5.1, in line order, before the line's quantity is applied. */
    public function cost(PlannedMovement $line, LedgerContext $context): BigDecimal;
}
```

Every method classifies a line by location usage. **Incoming** means from a non-projected location into a projected one. **Outgoing** means the reverse. **Internal** means projected to projected (transfers, including via Transit).

| Implementation | Behavior |
|---|---|
| `WeightedAverageCosting` **(default)** | Incoming: `new_avg = (old_qty·old_avg + in_total) / (old_qty + in_qty)`, where `old_qty` is the variant's total on hand across projected locations (or the location's on hand with location scope), read under lock. **If `old_qty ≤ 0`, then `new_avg = in_total / in_qty`**, which avoids division by zero and sign flips under negative stock. Outgoing: `total_cost = qty × avg`. Internal under global scope: costed at the average, with no change to it. Internal under location scope: outgoing at the source average, incoming at the destination. |
| `FifoCosting` | Incoming creates a `cost_layer`. Outgoing consumes the oldest layers, and `total_cost` is the exact sum of the slices. Rules in §6.1. |
| `StandardCosting` | `total_cost = qty × variants.standard_cost` for every line. |
| (serial items) | Specific identification under every method: the unit's cost is fixed when it is received (the given cost, else the cost it already had if it is coming back, else the method's) and used for each of its movements. A unit's movements are reversed newest first (§5.3 #5), so a reversal never takes it out at a cost it no longer has. Averages are adjusted by that cost. Serial units create no FIFO layers. |

- **Scope:** `costing.scope = location` is supported by FIFO (layers carry `location_id`) and by weighted average (the average lives on `stock_levels.average_cost`, so per lot for batch products). It is ignored by standard costing.
- **Reversals** use the original line's `total_cost` (§5.4); the costing method updates its averages or layers with that cost.
- **Rounding:** only `unit_cost` is ever rounded (display). `total_cost` and averages keep `cost_precision` decimals, and valuation always sums `total_cost`.
- Select the method with `config('inventory.costing.method')`. Projects can bind their own. Changing the method only applies from the next movement onward; switching to FIFO also needs `inventory:init-cost-layers`.

### 6.1 FIFO rules
- **Incoming stock without a cost** (uncosted receipts, count gains) takes the unit cost of the newest layer in its scope, else the variant's newest layer, else `standard_cost`. If there is none, the posting is refused and asks for a cost. An explicit cost of 0 is accepted.
- **Transfers, location scope:** the source's layers are consumed and recreated at the destination with the same costs and received dates. The receive and resolve legs consume the layers their own ship movement created, never another transfer's. `InTransitReport` then values what is outstanding from those layers.
- **Transfers, global scope:** layers are untouched. Shipping reads the cost without consuming, and receiving or returning carries it, so nothing is revalued in transit. A transit loss is outgoing and costs the layers it consumes. Totals per variant are exact; the ledger's value *per location* is not, so per-location value is quantity × the scope's layer cost.
- **Reversing a movement** removes the layers it created and restores the slices it consumed to their original layers. If a layer it created was already partly consumed, the reversal is refused with `CostLayerConsumed`; correct the stock with an adjustment instead.
- **Negative stock:** FIFO with `stock.allow_negative` is rejected as a configuration error in v0.1.
- **Seeding:** `inventory:init-cost-layers` closes older layers and seeds one per scope at the ledger's value for that scope. If that is not positive it uses `standard_cost` (coming from standard) or the average; if those are zero too, it lists the variant and requires a cost. It never seeds zero silently.
- **Movements older than the seed:** a transfer leg shipped before it consumes its scope oldest first. Reversing an older internal movement (location scope) consumes the location it leaves oldest first and recreates those layers where it returns; it is posted at that cost, the one exception to §5.4. Reversing an older outbound movement creates a layer at the original cost; reversing an older inbound one is refused.
- FIFO refuses to post, naming the command, when a scope's layer quantity differs from on hand, or when the variant has movements newer than its `last_movement_id` (posted under another method).
- **Integrity:** per scope, layer quantity = on hand. Per variant, layer cost − seeded cost = the ledger value of movements newer than the seed. For serial products, Σ `stock_units.unit_cost` in stock and in transit = the ledger value.

---

## 7. Reservations

- `ReserveStock(variant, location, qty, reservable, lot?, unit?, expiresAt?)` requires `available ≥ qty`, unless `stock.allow_negative` is true. It increments `stock_levels.reserved` under the same locking rules. The location must be a **stockable internal** location (not a parent warehouse). The lot is required for batch products and the unit for serial products, so every reservation lands on exactly one `stock_levels` row. Reserving "somewhere in a warehouse" is a module concern: the module picks a bin and then reserves.
- `ReleaseReservation` and `FulfillReservation` decrement `reserved`. Fulfilling normally happens inside the same transaction as the `IssueStock` that consumes it.
- `inventory:expire-reservations`, run by the scheduler every minute, releases reservations past `expires_at`.
- Reserving a serial item sets `stock_units.status = reserved`.

---

## 8. Public API surface

### 8.1 Actions (`Eloysium\Inventory\Actions`)
Each Action is invokable, resolved from the container, and takes a readonly DTO. It returns a model or a `PostedBatch`. It throws `InventoryException` subclasses (§8.4).

| Action | Purpose |
|---|---|
| **Catalog** | |
| `CreateProduct`, `UpdateProduct`, `ArchiveProduct` | Creates the default variant and unit conversions. `type`, `tracking_type` and `base_unit_id` are fixed at creation; changing them safely needs the ledger (M2). |
| `CreateCategory`, `UpdateCategory` | Enforces max depth (including the moved subtree) and prevents cycles. |
| `SetDefaultVariant` | |
| `CreateVariant`, `UpdateVariant`, `ArchiveVariant` | |
| `CreateLocation`, `UpdateLocation`, `MoveLocation`, `ArchiveLocation` | Maintains `full_code` for the whole subtree. Archiving needs all children archived first; the "no stock on hand" rule arrives with the ledger in M2. |
| `CreateLot`, `UpdateLot` | A receipt that names an existing lot with a different expiry or manufacturing date is refused. Changing `expires_at` clears `expiry_notified_at`. Dates are `Y-m-d` or full ISO 8601 timestamps; nothing looser. Retrying a request by the old code of a lot renamed since is a conflict; use its id. |
| `RegisterStockUnits`, `UpdateStockUnit` | Bulk-creates serials without stock, all or none; `ReceiveStock` creates and receives them in one step. Update corrects the serial number, lot and custom fields only. Retrying a request by the old number of a serial corrected since is a conflict; use its id. |
| **Stock** | |
| `ReceiveStock` | Ad-hoc receipt with cost. Creates the lot or serials given by code when they don't exist yet; so does `ImportOpeningStock`. Serial products pass `units`, one per unit of quantity; an int is an id and a string a serial number. |
| `IssueStock` | Ad-hoc issue. |
| `TransferStock` | Immediate internal move. |
| `AdjustStock` | One-line quick adjustment that creates a posted adjustment document. |
| `ScrapStock` | |
| `ReverseMovementBatch` | |
| `ImportOpeningStock` | Takes an iterable of rows (the starter handles file parsing). Fails all-or-nothing, with errors reported per row. Rows of batch products name a `lot`, rows of serial products list `units`; missing ones are created in the same transaction. A row may name a new lot by code alone when another row, before or after it, gives the lot's dates; rows whose dates differ are refused. |
| **Documents** | |
| `CreateAdjustment`, `PostAdjustment`, `CancelAdjustment` | |
| `CreateTransfer`, `ShipTransfer`, `ReceiveTransfer`, `ResolveTransferDiscrepancy`, `CancelTransfer`, `ReverseTransfer` | A transfer's legs are reversed together by `ReverseTransfer` (or `CancelTransfer` while in transit), never one batch at a time. |
| `CreateStockCount`, `StartStockCount`, `RecordCount`, `CompleteStockCount`, `PostStockCount`, `CancelStockCount` | M3. `PostStockCount(zeroUncounted: true)` treats uncounted lines as zero. |
| **Reservations** | `ReserveStock`, `ReleaseReservation`, `FulfillReservation` |
| **Utility** | `ConvertQuantity` (unit → base unit and back) |

Every stock Action accepts an optional `idempotencyKey`, `occurredAt`, `reason`, `notes`, `meta` and `source` (morph). Outgoing Actions (`IssueStock`, `TransferStock`, `ScrapStock`) also accept `reservationIds`, which are fulfilled in the same transaction (§5.3 #6).

### 8.2 Queries (`Eloysium\Inventory\Queries`), read-only
- `StockQuery::for($variant)->at($location)->withDescendants()->onHand()|available()|reserved()`
- `StockQuery::byLot($variant, $location)` and `expiringBefore($date)`
- `MovementQuery`: filterable history for a variant, location, lot, unit or source
- `StockValuation::asOf($date)`: quantity × cost per variant and location
- `ReorderQuery::belowMinimum()`

Starters build tables and dashboards from these, so no SQL lives in the UI layer. Reports built on them are specified in §8.6.

### 8.3 Events (`Eloysium\Inventory\Events`), dispatched after commit
| Event | Payload |
|---|---|
| `StockMoved` | `PostedBatch` (every movement in the batch) |
| `StockBelowReorderPoint` | variant, location, available, rule |
| `StockReturnedAboveReorderPoint` | variant, location |
| `LotExpiringSoon` | Fired by `inventory:check-expiry` |
| `AdjustmentPosted`, `TransferShipped`, `TransferReceived`, `StockCountPosted` | document |
| `MovementBatchReversed` | original and reversal batch |
| `StockReserved`, `ReservationReleased`, `ReservationFulfilled` | reservation |
| `ProductCreated/Updated/Archived`, `VariantCreated/Updated/Archived`, `LocationCreated/Updated/Archived` | model |

Before-hooks for vetoing a post use the `MovementGuard` contract (§9.2), not events.

### 8.4 Exceptions
Every exception extends `Eloysium\Inventory\Exceptions\InventoryException`. Each has a stable `errorCode()` string so UIs can translate it (`getCode()` is reserved by PHP):

`InsufficientStock`, `InsufficientAvailableStock`, `LotRequired`, `LotExpired`, `CostLayerConsumed`, `SerialRequired`, `SerialNotAtLocation`, `InvalidStockUnit`, `InvalidLocation`, `LocationNotStockable`, `InvalidQuantityPrecision`, `InvalidUnitConversion`, `TrackingTypeLocked`, `DocumentStateInvalid`, `MovementAlreadyReversed`, `BeforeLockDate`, `NonStockableProduct`, `IdempotencyKeyConflict`, `ReservationInvalid`.

### 8.5 HTTP API (optional, off by default)
- `config('inventory.api.enabled')` registers routes under `config('inventory.api.prefix')` (default `api/inventory`) with configurable middleware (default `['api', 'auth:sanctum']`).
- Thin controllers call the Actions and return `JsonResource`s from `Eloysium\Inventory\Http\Resources`. Both starters reuse these resources, and the Inertia starter uses them for page props.
- Endpoints: CRUD for products, variants, locations and categories; `GET stock`, `GET movements`; `POST receive|issue|transfer|adjust`; document endpoints; and an `Idempotency-Key` header mapped to `idempotencyKey`.
- Authorization goes through Gate abilities (§9.6).

### 8.6 Reporting
Core supplies the **data** for inventory reports; starters supply the screens, charts and exports (CSV, Excel, PDF). Every report is a read-only class in `Eloysium\Inventory\Reports`, built only from the ledger (`stock_movements`), the projection (`stock_levels`) and document tables, so it is always consistent with posted stock.

#### Shared contract
- **Input**: a readonly `ReportFilter` DTO. Every field is optional and each report documents which it honours:
  `from`, `to` (business dates, on `occurred_at`); `asOf`; `locations` (each includes its subtree); `categories` (include subcategories); `products`, `variants`; `types` (movement types); `reasons`; `includeTransit` (default true for quantity and value, never counted as available); `includeArchived` (default false); `groupBy` (report-specific: `variant`, `product`, `category`, `location`, `warehouse`, `reason`, `day`, `month`).
- **Output**: a `ReportResult` with `rows()` (a `LazyCollection` of readonly row DTOs), `paginate($perPage)` (keyset pagination where the report has a natural order), `totals()` (one row DTO), and `meta` (filter echo, currency, generated_at).
- **Numbers**: quantities and money are decimal strings (scale 6 for quantity, `cost_precision` for money); never floats. Quantities are in base units, with the base unit code on each row. Money is display-only in `INVENTORY_CURRENCY`.
- **As-of semantics**: an as-of figure sums movements with `occurred_at ≤ asOf`. Quantities are exact even with backdating; values follow posting order (§5.5, §15 #7).
- **Exports**: `rows()` streams with a cursor, so a starter can write a 1M-row CSV in constant memory.
- **Authorization**: reports do no auth. Starters gate them with the `inventory.reports.view` ability (§9.6).

#### Reports
| # | Report | What it answers | Source | Milestone |
|---|---|---|---|---|
| R1 | `StockOnHandReport` | Current on hand, reserved, available and value per variant × location; grouped up to warehouse, category or product. | `stock_levels` (+ average or FIFO layers for value) | M2 data, report M5 |
| R2 | `StockAsOfReport` | On hand and value per variant × location at a past date. | ledger sums to `asOf` | M5 |
| R3 | `StockCardReport` | Stock card (kardex) for one variant, optionally one location subtree: opening balance at `from`, every movement in the period with in, out, running balance, unit and total cost, reason, source and user, then the closing balance. | ledger, ordered `(occurred_at, id)` | M5 |
| R4 | `MovementSummaryReport` | Per period and group: opening, received, issued, transferred in, transferred out, adjusted +/−, counted +/−, scrapped, closing; quantity and value. Internal `count` movements (misplaced serials) go under transferred in/out, not counted +/−. Opening + net = closing is asserted in tests. | ledger | M5 |
| R5 | `ValuationReport` | Inventory value at `asOf` (default now) by variant, location, warehouse or category; reconciles with R1 when `asOf` is now. | ledger `total_cost` sums | M5 |
| R6 | `ShrinkageReport` | Losses and gains from adjustments, counts and scrap, by reason, location and period; quantity and value. | ledger (types `adjustment`, `count`, `scrap`; not internal `count` movements, which lose nothing) | M5 |
| R7 | `CountVarianceReport` | For a stock count: system vs counted quantity, difference and its value, per line, with totals and accuracy % (lines with zero difference / lines counted). | `stock_count_lines` (stored at posting) | M3 |
| R8 | `InTransitReport` | Open transfers: shipped, received, outstanding, value and age since `shipped_at`; plus discrepancies awaiting resolution. | `stock_transfers` + ledger | M3 |
| R9 | `ReorderReport` | Variants at or below their reorder point: available, min, max, suggested quantity. | `reorder_rules` + `stock_levels` | M5 |
| R10 | `ExpiryReport` | Lots expiring before a date, with on hand and value per location. | `lots` + `stock_levels` | M4 |
| R11 | `AgingReport` | Slow-moving and dead stock: on hand with the last inbound and last outbound date per variant × location, bucketed (0–30, 31–90, 91–180, 180+ days since last outbound). | ledger + `stock_levels` | M5 |
| — | Integrity | Drift between ledger and projection. | `inventory:check-integrity` (exists) | M2 |

R1 and R5 must agree to the cent for the same scope at the same instant, and R4's closing must equal R2 at `to`; these reconciliations are part of the test suite, run against the M2 property-test data.

#### Schema and behaviour this requires
These land before M3 builds on them. v0.1 is not tagged, so the M2 migration is amended in place rather than adding a migration.
1. **`stock_movements` indexes**: replace the single-column `(from_location_id)` and `(to_location_id)` with `(from_location_id, occurred_at)` and `(to_location_id, occurred_at)` (as-of and period queries per location), and add `(type, occurred_at)` (R6, R4 by type). `(variant_id, occurred_at)` stays, for R3.
2. **Movement source = document line.** A movement's `source` is the line that caused it (`stock_adjustment_lines`, `stock_transfer_lines`, `stock_count_lines`); the batch's `source` stays the document header. `PlannedMovement` gains an optional per-line source. This gives per-line drill-down from any report row to its document.
3. **`stock_count_lines`** stores `system_quantity` when the line is counted and, at posting, `difference_quantity`, `difference_cost`, plus `reason` (default from the count). R7 reads these, so the variance never changes after posting.
4. **`stock_transfer_lines`**: no change; value in transit comes from the ship movements.

#### Performance
Reports run directly on the ledger in v0.1, relying on the indexes above. Period-closing snapshots, which the as-of reports (R2, R4, R5) would start from on very large ledgers, are deferred until a project needs them (§15 #8).

---

## 9. Extension points

### 9.1 Configuration (`config/inventory.php`, abridged)
```php
return [
    'table_prefix' => 'inv_',
    'features' => [
        'lots' => false,
        'serials' => false,
        'reservations' => true,
        'stock_counts' => true,
    ],
    'stock' => [
        'allow_negative' => false,
        'enforce_available' => false,
        'allow_backdating' => false,
        'lock_date' => null,
    ],
    'transfers' => ['two_step' => true],
    'lots' => ['allow_expired_issue' => false, 'expiry_warning_days' => 30],
    'costing' => [
        'method' => 'weighted_average',   // weighted_average | fifo | standard | FQCN
        'scope' => 'global',              // global | location
        'currency' => env('INVENTORY_CURRENCY'), // required; set at install, no default
        'cost_precision' => 6,
    ],
    'categories' => ['max_depth' => 5],
    'models' => [                         // override with your own subclasses
        'product' => \Eloysium\Inventory\Models\Product::class,
        'variant' => \Eloysium\Inventory\Models\Variant::class,
        'location' => \Eloysium\Inventory\Models\Location::class,
        // ... every model
    ],
    'user_model' => null,                 // defaults to auth provider model
    'api' => ['enabled' => false, 'prefix' => 'api/inventory', 'middleware' => ['api', 'auth:sanctum']],
    'numbering' => [
        'adjustment' => ['prefix' => 'ADJ-', 'padding' => 6],
        'transfer' => ['prefix' => 'TRF-', 'padding' => 6],
        'stock_count' => ['prefix' => 'CNT-', 'padding' => 6],
    ],
    'unit_conversions' => [ /* g↔kg, ml↔l, ... */ ],
];
```

### 9.2 Contracts (bind your own in a service provider)
| Contract | Default | Purpose |
|---|---|---|
| `CostingMethod` | `WeightedAverageCosting` | §6 |
| `SkuGenerator` | `PatternSkuGenerator` (`{CATEGORY}-{SEQ}`) | Generates a SKU when none is given. |
| `NumberGenerator` | `SequenceNumberGenerator` | Document numbers. |
| `MovementGuard` (tagged `MovementGuard::TAG`, many) | `StockCountFreezeGuard` | Called inside the posting transaction after line validation, before any write; throws to veto. Used for project-specific business rules. |
| `CurrentUserResolver` | `auth()->id()` | Fills `created_by` (useful for queue jobs and imports). |
| `LocationStockPolicy` | Uses the `is_stockable` flag | Decides whether a location accepts stock. |

### 9.3 Model overrides
Every relationship and query resolves models through `Inventory::model('product', Product::class)`, which reads `config('inventory.models')` and requires the override to extend the package model. A project can extend `Product` to add relations or casts without forking. Morph aliases (`inventory.product`, `inventory.location`, …) are registered with `Relation::morphMap`, **not** `enforceMorphMap`, which would break the host app's own polymorphic relations.

### 9.4 Custom fields
- Definitions live in `custom_field_definitions`. Values sit in each entity's `custom_fields` JSON column.
- A `HasCustomFields` trait provides `customField('warranty_months')` and `setCustomFields([...])`, and validates values against the definitions with Laravel's validator.
- `CustomFields::rulesFor('product')` and `CustomFields::definitionsFor('product')` give starters what they need to render forms automatically in Filament or Vue.
- Filterable fields: indexed generated columns are a v2 concern. v1 filters with JSON path queries.

### 9.5 Reason codes
Adjustment and scrap reasons such as `damaged`, `lost`, `found`, `expired` and `correction` come from config and can be extended per project. A reason is stored as a string on the movement.

### 9.6 Authorization
Core does **not** depend on any permissions package. It ships:
- An `Ability` enum: `inventory.products.view|manage`, `inventory.locations.manage`, `inventory.stock.view|receive|issue|transfer|adjust|reverse`, `inventory.counts.manage`, `inventory.reservations.manage`, `inventory.reports.view`, `inventory.settings.manage`.
- Policies that check those abilities through `Gate`.
- A `PermissionSeeder` helper that returns the ability list, so starters can seed spatie/laravel-permission or a package of their choice.

Actions do **not** authorize. Callers (controllers, Filament resources) authorize, which keeps Actions usable from queues and imports.

---

## 10. Console commands
| Command | Purpose |
|---|---|
| `inventory:install` | Publish config, run migrations, seed system locations and base units. |
| `inventory:rebuild-levels {--variant=}` | Recompute `stock_levels`, and the location, status and cost of serial units, from the ledger. |
| `inventory:check-integrity` | Compare the ledger with the projection (levels, lots, serial locations, status and cost, FIFO layers) and report drift (non-zero exit code if any). Meant for the scheduler. |
| `inventory:init-cost-layers` | Seed FIFO layers from stock on hand when switching to FIFO (§6.1). |
| `inventory:expire-reservations` | §7 |
| `inventory:check-reorder` | Re-evaluate reorder rules and fire events (backstop for missed events). |
| `inventory:check-expiry` | Fire `LotExpiringSoon`, once per lot, for lots with stock. |

---

## 11. Integration points for modules (preview)
Module specs (purchasing, sales, warehouse, assets) build only on these:
- **Documents** call the stock Actions with `source` set to their line model, which gives traceability from a movement back to its PO line.
- **New movement types** go through `MovementTypeRegistry`.
- **Reservations** use `ReserveStock` with the module's line as the `reservable`.
- **Custom fields** come from registering a new `entity` alias.
- **Rules** are added as `MovementGuard` implementations.
- **Assets module**: assignment is a module concern (`asset_assignments` referencing `stock_units`). Core only knows the location and status.

---

## 12. Directory layout
```
inventory-core/
├── composer.json
├── config/inventory.php
├── database/
│   ├── migrations/
│   └── seeders/ (SystemLocationsSeeder, UnitsSeeder)
├── docs/SPEC.md
├── routes/api.php
├── src/
│   ├── InventoryServiceProvider.php
│   ├── Inventory.php                (facade root: model resolution, registries)
│   ├── Actions/{Catalog,Stock,Documents,Reservations}/
│   ├── Contracts/
│   ├── Costing/
│   ├── Data/                        (readonly DTOs)
│   ├── Enums/                       (TrackingType, LocationUsage, MovementType, Ability…)
│   ├── Events/
│   ├── Exceptions/
│   ├── Http/{Controllers,Requests,Resources}/
│   ├── Ledger/                      (StockLedger, MovementBatch, PostedBatch, locking)
│   ├── Models/
│   ├── Policies/
│   ├── Queries/
│   ├── Support/                     (Quantity value object over brick/math, CustomFields)
│   └── Console/
└── tests/
    ├── Arch/
    ├── Unit/
    └── Feature/
```

---

## 13. Quality bar
- **Architecture tests**: `src` must not use `Filament`, `Inertia` or `Livewire`. Only `Ledger` may write `StockMovement`/`StockLevel`. Actions must not call `auth()` or `request()`. Enums are backed.
- **Ledger tests**: one test per invariant in §5.3, including negative cases.
- **Property-style test**: run random sequences of receive, issue, transfer, adjust and reverse, then assert after each step that the projection equals the ledger sum and that no internal location goes negative.
- **Concurrency test**: on MySQL/Postgres only, in CI with a real database. Run two parallel issues against the last unit; exactly one should succeed.
- **Costing tests**: hand-computed scenarios for FIFO and weighted average, including layer spanning and transfers.
- **Static analysis**: Larastan level 8. CI matrix of PHP 8.3/8.4 × the supported Laravel versions × MySQL/Postgres.

---

## 14. Milestones
| Milestone | Scope | Done when |
|---|---|---|
| **M1 Foundation** | Package skeleton, config, enums, Quantity value object, migrations for catalog and locations, catalog Actions, model overrides, custom fields, arch tests | Products, variants and the location tree can be created in testbench. |
| **M2 Ledger** | Batches and idempotency, `StockLedger` with the full lock order, movements, levels (internal + transit), Receive/Issue/Transfer/Scrap/Reverse, **numbering + adjustment documents** (so `AdjustStock` and document reversal work), weighted average costing (both scopes), events, integrity and rebuild commands | Every §5.3 invariant is tested, the property test is green, and the concurrency test passes on MySQL and Postgres. |
| **M3 Documents** | Reporting groundwork (§8.6: movement indexes, per-line movement source), two-step transfers with discrepancy resolution, stock counts with stored variance, opening stock import, `CountVarianceReport` and `InTransitReport` | Full document flows pass, including reversal. |
| **M4 Tracking** | Lots and expiry, serial units, FIFO and standard costing, `ExpiryReport` | Tests for batch and serial invariants plus FIFO scenarios. |
| **M5 Reservations + API** | Reservations, queries, the remaining §8.6 reports with their reconciliation tests, reorder rules, HTTP API and resources | Ready for `inventory-filament` to use from start to finish. Tag **v0.1.0**. |

`inventory-filament` development can start in parallel from M2, through the path repository.

---

## 15. Decisions (resolved 2026-12-22)
1. **Package**: `eloysium/inventory-core`, namespace `Eloysium\Inventory`.
2. **Currency**: no default. `inventory:install` asks for it and writes `INVENTORY_CURRENCY` to `.env`. It is display-only, so posting stock never depends on it.
3. **Negative stock**: off by default (`stock.allow_negative = false`). Projects opt in.
4. **Laravel support**: the latest two major versions.
5. **Asset depreciation**: belongs in the assets module, not core costing.
6. **Table prefix**: `inv_` by default, configurable.
7. **Backdated valuation**: not exact in v1. Quantities are always exact; costs follow posting order (see §5.5). Exact recalculation may come in a later version.
8. **Reporting** (decided 2026-12-22): core ships the inventory reports in §8.6, including the aging report (R11); starters build their UI and exports. Sales and purchasing analytics belong to modules. Period-closing snapshots for faster as-of reports come after v0.1, when a project needs them.
9. **FIFO reversal** (decided 2026-12-23): reversing an inbound movement whose layer was partly consumed is refused (§6.1).
10. **Misplaced serials in a count** (decided 2026-12-23): posting moves the unit when both locations are in the counted subtree, and is refused otherwise (§4.3).
11. **FIFO with negative stock** (decided 2026-12-23): not supported in v0.1 (§6.1).

No open questions remain for v0.1.
