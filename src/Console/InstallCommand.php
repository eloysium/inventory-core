<?php

namespace Eloysium\Inventory\Console;

use Eloysium\Inventory\Database\Seeders\SystemLocationsSeeder;
use Eloysium\Inventory\Database\Seeders\UnitsSeeder;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'inventory:install
        {--currency= : ISO 4217 currency code, e.g. PHP or USD}
        {--no-migrate : Skip running migrations}';

    protected $description = 'Publish config, run migrations, seed system locations and units, and set the currency';

    public function handle(): int
    {
        $this->callSilently('vendor:publish', ['--tag' => 'inventory-config']);
        $this->components->info('Published config/inventory.php');

        if (! $this->option('no-migrate')) {
            $this->call('migrate', ['--force' => true]);
        }

        $this->call('db:seed', ['--class' => SystemLocationsSeeder::class, '--force' => true]);
        $this->call('db:seed', ['--class' => UnitsSeeder::class, '--force' => true]);

        $currency = $this->option('currency') ?: config('inventory.costing.currency');

        if (! $currency && $this->input->isInteractive()) {
            $currency = $this->ask('Which currency does this installation use? (ISO 4217 code, e.g. PHP, USD)');
        }

        if (! is_string($currency) || ! preg_match('/^[A-Za-z]{3}$/', $currency)) {
            $this->components->warn('No valid currency set. Add INVENTORY_CURRENCY=XXX to your .env file.');

            return self::SUCCESS;
        }

        $this->writeEnv('INVENTORY_CURRENCY', strtoupper($currency));
        $this->components->info('Inventory installed. Currency: '.strtoupper($currency));

        return self::SUCCESS;
    }

    private function writeEnv(string $key, string $value): void
    {
        $path = $this->laravel->environmentFilePath();

        if (! is_file($path)) {
            $this->components->warn("No .env file found. Add {$key}={$value} manually.");

            return;
        }

        $contents = (string) file_get_contents($path);
        $line = "{$key}={$value}";

        $contents = preg_match("/^{$key}=.*$/m", $contents)
            ? (string) preg_replace("/^{$key}=.*$/m", $line, $contents)
            : rtrim($contents).PHP_EOL.$line.PHP_EOL;

        file_put_contents($path, $contents);
    }
}
