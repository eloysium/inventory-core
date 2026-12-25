<?php

namespace Eloysium\Inventory\Console;

use Eloysium\Inventory\Ledger\LevelRebuilder;
use Eloysium\Inventory\Ledger\UnitRebuilder;
use Illuminate\Console\Command;

class RebuildLevelsCommand extends Command
{
    protected $signature = 'inventory:rebuild-levels {--variant= : Only this variant id}';

    protected $description = 'Recompute stock_levels.on_hand, and the location, status and cost of serial units, from the stock ledger';

    public function handle(LevelRebuilder $levels, UnitRebuilder $units): int
    {
        $variant = $this->option('variant');
        $variant = is_numeric($variant) ? (int) $variant : null;
        $levelCount = $levels->rebuild($variant);
        $unitCount = $units->rebuild($variant);

        $this->components->info("Rebuilt {$levelCount} stock level(s) and {$unitCount} serial unit(s) from the ledger.");

        return self::SUCCESS;
    }
}
