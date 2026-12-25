<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Table prefix
    |--------------------------------------------------------------------------
    | Prepended to every inventory table so it never clashes with tables the
    | host application already has (e.g. its own `products`).
    */
    'table_prefix' => env('INVENTORY_TABLE_PREFIX', 'inv_'),

    /*
    |--------------------------------------------------------------------------
    | Features
    |--------------------------------------------------------------------------
    */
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

    'transfers' => [
        'two_step' => true,
    ],

    'lots' => [
        'allow_expired_issue' => false,
        'expiry_warning_days' => 30,
    ],

    'costing' => [
        'method' => 'weighted_average', // weighted_average | fifo | standard | FQCN
        'scope' => 'global',            // global | location
        'currency' => env('INVENTORY_CURRENCY'), // required; set by inventory:install, display only
        'cost_precision' => 6,
    ],

    'categories' => [
        'max_depth' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    | Swap any model for your own subclass to add relations, casts or scopes.
    */
    'models' => [
        'category' => \Eloysium\Inventory\Models\Category::class,
        'unit' => \Eloysium\Inventory\Models\UnitOfMeasure::class,
        'product' => \Eloysium\Inventory\Models\Product::class,
        'variant' => \Eloysium\Inventory\Models\Variant::class,
        'product_unit' => \Eloysium\Inventory\Models\ProductUnit::class,
        'location' => \Eloysium\Inventory\Models\Location::class,
        'custom_field_definition' => \Eloysium\Inventory\Models\CustomFieldDefinition::class,
        'sequence' => \Eloysium\Inventory\Models\Sequence::class,
        'lot' => \Eloysium\Inventory\Models\Lot::class,
        'stock_unit' => \Eloysium\Inventory\Models\StockUnit::class,
        'stock_movement_batch' => \Eloysium\Inventory\Models\StockMovementBatch::class,
        'stock_movement' => \Eloysium\Inventory\Models\StockMovement::class,
        'stock_level' => \Eloysium\Inventory\Models\StockLevel::class,
        'stock_adjustment' => \Eloysium\Inventory\Models\StockAdjustment::class,
        'stock_adjustment_line' => \Eloysium\Inventory\Models\StockAdjustmentLine::class,
        'stock_transfer' => \Eloysium\Inventory\Models\StockTransfer::class,
        'stock_transfer_line' => \Eloysium\Inventory\Models\StockTransferLine::class,
        'stock_count' => \Eloysium\Inventory\Models\StockCount::class,
        'stock_count_line' => \Eloysium\Inventory\Models\StockCountLine::class,
    ],

    'user_model' => null,

    'api' => [
        'enabled' => false,
        'prefix' => 'api/inventory',
        'middleware' => ['api', 'auth:sanctum'],
    ],

    'sku' => [
        'pattern' => '{CATEGORY}-{SEQ}',
        'fallback_category' => 'SKU',
        'padding' => 5,
    ],

    'numbering' => [
        'adjustment' => ['prefix' => 'ADJ-', 'padding' => 6],
        'transfer' => ['prefix' => 'TRF-', 'padding' => 6],
        'stock_count' => ['prefix' => 'CNT-', 'padding' => 6],
    ],

    /*
    |--------------------------------------------------------------------------
    | Same-dimension unit factors
    |--------------------------------------------------------------------------
    | Factor of each unit code relative to its dimension's reference unit.
    | g -> kg = 0.001 / 1. Cross-dimension units (1 box = 12 pcs) are declared
    | per product in product_units instead.
    */
    'unit_factors' => [
        'pcs' => '1',
        'dozen' => '12',
        'kg' => '1',
        'g' => '0.001',
        'mg' => '0.000001',
        'l' => '1',
        'ml' => '0.001',
        'm' => '1',
        'cm' => '0.01',
        'mm' => '0.001',
    ],

    'reasons' => [
        'damaged', 'lost', 'found', 'expired', 'correction', 'theft', 'sample',
    ],

];
