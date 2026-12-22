<?php

use Eloysium\Inventory\Database\Seeders\SystemLocationsSeeder;
use Eloysium\Inventory\Enums\LocationUsage;
use Eloysium\Inventory\Models\Location;
use Eloysium\Inventory\Models\UnitOfMeasure;
use Illuminate\Support\Facades\Schema;

it('creates prefixed tables', function () {
    expect(Schema::hasTable('inv_products'))->toBeTrue()
        ->and(Schema::hasTable('inv_locations'))->toBeTrue()
        ->and(Schema::hasTable('products'))->toBeFalse();
});

it('seeds system locations once, looked up by usage', function () {
    $this->seed(SystemLocationsSeeder::class); // second run is a no-op

    expect(Location::query()->where('is_system', true)->count())->toBe(5)
        ->and(Location::system(LocationUsage::Supplier)->full_code)->toBe('SUPPLIERS')
        ->and(Location::system(LocationUsage::Transit)->is_stockable)->toBeTrue()
        ->and(Location::system(LocationUsage::Customer)->is_stockable)->toBeFalse();
});

it('seeds base units', function () {
    expect(UnitOfMeasure::query()->where('code', 'pcs')->value('precision'))->toBe(0)
        ->and(UnitOfMeasure::query()->where('code', 'kg')->value('precision'))->toBe(3);
});

it('install command writes the currency to the env file', function () {
    $dir = sys_get_temp_dir().'/inventory-install-'.uniqid();
    mkdir($dir);
    file_put_contents($dir.'/.env', "APP_NAME=Test\n");
    $this->app->useEnvironmentPath($dir);

    $this->artisan('inventory:install', ['--currency' => 'usd', '--no-migrate' => true])
        ->assertSuccessful();

    expect(file_get_contents($dir.'/.env'))->toContain('INVENTORY_CURRENCY=USD');

    $this->artisan('inventory:install', ['--currency' => 'php', '--no-migrate' => true]);

    $env = file_get_contents($dir.'/.env');
    expect($env)->toContain('INVENTORY_CURRENCY=PHP')->not->toContain('INVENTORY_CURRENCY=USD');

    @unlink($dir.'/.env');
    @rmdir($dir);
    // The command publishes config into Testbench's skeleton app; don't leave it behind.
    @unlink(config_path('inventory.php'));
});
