<?php

namespace Eloysium\Inventory\Tests;

use Eloysium\Inventory\Database\Seeders\SystemLocationsSeeder;
use Eloysium\Inventory\Database\Seeders\UnitsSeeder;
use Eloysium\Inventory\InventoryServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [InventoryServiceProvider::class];
    }

    /**
     * DB_CONNECTION=testing uses in-memory SQLite. CI sets mysql or pgsql
     * with the usual DB_* variables to run the suite on a real database.
     */
    protected function defineEnvironment($app): void
    {
        $connection = env('DB_CONNECTION', 'testing');

        if (in_array($connection, ['mysql', 'pgsql'], true)) {
            $app['config']->set('database.default', $connection);
            $app['config']->set("database.connections.{$connection}", array_merge(
                $app['config']->get("database.connections.{$connection}", []),
                [
                    'host' => env('DB_HOST', '127.0.0.1'),
                    'port' => env('DB_PORT', $connection === 'mysql' ? 3306 : 5432),
                    'database' => env('DB_DATABASE', 'inventory_test'),
                    'username' => env('DB_USERNAME', 'root'),
                    'password' => env('DB_PASSWORD', ''),
                ],
            ));
        }
    }

    protected function afterRefreshingDatabase(): void
    {
        $this->seed([SystemLocationsSeeder::class, UnitsSeeder::class]);
    }
}
