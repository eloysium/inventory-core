<?php

namespace Eloysium\Inventory\Console;

use Eloysium\Inventory\Ledger\LevelRebuilder;
use Eloysium\Inventory\Ledger\UnitRebuilder;
use Illuminate\Console\Command;

class CheckIntegrityCommand extends Command
{
    protected $signature = 'inventory:check-integrity {--variant= : Only this variant id}';

    protected $description = 'Compare cached stock levels and serial units with the stock ledger; exits non-zero on drift';

    public function handle(LevelRebuilder $levels, UnitRebuilder $units): int
    {
        $variant = $this->option('variant');
        $variant = is_numeric($variant) ? (int) $variant : null;
        $levelDrift = $levels->drift($variant);
        $unitDrift = $units->drift($variant);

        if ($levelDrift === [] && $unitDrift === []) {
            $this->components->info('Stock levels and serial units match the ledger.');

            return self::SUCCESS;
        }

        if ($levelDrift !== []) {
            $this->components->error(count($levelDrift).' stock level(s) differ from the ledger. Run inventory:rebuild-levels to fix.');
            $this->table(['Variant', 'Location', 'Lot', 'Ledger', 'Level'], array_map('array_values', $levelDrift));
        }

        if ($unitDrift !== []) {
            $this->components->error(count($unitDrift).' serial unit(s) differ from the ledger. Run inventory:rebuild-levels to fix.');
            $this->table(['Variant', 'Serial', 'Ledger', 'Unit'], array_map('array_values', $unitDrift));
        }

        return self::FAILURE;
    }
}
