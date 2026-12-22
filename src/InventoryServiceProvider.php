<?php

namespace Eloysium\Inventory;

use Eloysium\Inventory\Console\InstallCommand;
use Eloysium\Inventory\Contracts\CurrentUserResolver;
use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Contracts\SkuGenerator;
use Eloysium\Inventory\Support\AuthCurrentUserResolver;
use Eloysium\Inventory\Support\PatternSkuGenerator;
use Eloysium\Inventory\Support\SequenceNumberGenerator;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class InventoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/inventory.php', 'inventory');

        $this->app->bindIf(SkuGenerator::class, PatternSkuGenerator::class);
        $this->app->bindIf(NumberGenerator::class, SequenceNumberGenerator::class);
        $this->app->bindIf(CurrentUserResolver::class, AuthCurrentUserResolver::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->registerMorphMap();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/inventory.php' => config_path('inventory.php'),
            ], 'inventory-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'inventory-migrations');

            $this->commands([InstallCommand::class]);
        }
    }

    /**
     * Register morph aliases without enforcing a morph map, so the host
     * application's own polymorphic relations keep working unchanged.
     */
    protected function registerMorphMap(): void
    {
        $map = [];

        foreach ((array) config('inventory.models', []) as $key => $class) {
            $map['inventory.'.$key] = $class;
        }

        Relation::morphMap($map);
    }
}
