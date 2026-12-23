<?php

namespace Eloysium\Inventory\Console;

use Eloysium\Inventory\Ledger\LevelRebuilder;
use Illuminate\Console\Command;

class CheckIntegrityCommand extends Command
{
    protected $signature = 'inventory:check-integrity {--variant= : Only this variant id}';

    protected $description = 'Compare cached stock levels with the stock ledger; exits non-zero on drift';

    public function handle(LevelRebuilder $rebuilder): int
    {
        $variant = $this->option('variant');
        $drift = $rebuilder->drift(is_numeric($variant) ? (int) $variant : null);

        if ($drift === []) {
            $this->components->info('Stock levels match the ledger.');

            return self::SUCCESS;
        }

        $this->components->error(count($drift).' stock level(s) differ from the ledger. Run inventory:rebuild-levels to fix.');
        $this->table(['Variant', 'Location', 'Lot', 'Ledger', 'Level'], array_map('array_values', $drift));

        return self::FAILURE;
    }
}
