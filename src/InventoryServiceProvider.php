<?php

namespace Eloysium\Inventory;

use Eloysium\Inventory\Console\CheckIntegrityCommand;
use Eloysium\Inventory\Console\InstallCommand;
use Eloysium\Inventory\Console\RebuildLevelsCommand;
use Eloysium\Inventory\Contracts\CostingMethod;
use Eloysium\Inventory\Contracts\MovementGuard;
use Eloysium\Inventory\Contracts\CurrentUserResolver;
use Eloysium\Inventory\Contracts\NumberGenerator;
use Eloysium\Inventory\Contracts\SkuGenerator;
use Eloysium\Inventory\Guards\StockCountFreezeGuard;
use Eloysium\Inventory\Costing\StandardCosting;
use Eloysium\Inventory\Costing\WeightedAverageCosting;
use Eloysium\Inventory\Exceptions\InvalidConfiguration;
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
        $this->app->bindIf(CostingMethod::class, fn ($app) => $app->make(self::costingClass()));

        // Built-in movement guards (spec §9.2); projects tag their own the same way.
        $this->app->tag([StockCountFreezeGuard::class], MovementGuard::TAG);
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

            $this->commands([InstallCommand::class, RebuildLevelsCommand::class, CheckIntegrityCommand::class]);
        }
    }

    /** @return class-string<CostingMethod> */
    public static function costingClass(): string
    {
        $method = config('inventory.costing.method', 'weighted_average');

        $class = match ($method) {
            'weighted_average' => WeightedAverageCosting::class,
            'standard' => StandardCosting::class,
            default => $method,
        };

        if (! is_string($class) || ! is_a($class, CostingMethod::class, true)) {
            throw InvalidConfiguration::missing('inventory.costing.method (weighted_average, standard, or a CostingMethod class)');
        }

        return $class;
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
