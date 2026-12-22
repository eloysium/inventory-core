<?php

namespace Eloysium\Inventory\Console;

use Eloysium\Inventory\Ledger\LevelRebuilder;
use Illuminate\Console\Command;

class RebuildLevelsCommand extends Command
{
    protected $signature = 'inventory:rebuild-levels {--variant= : Only this variant id}';

    protected $description = 'Recompute stock_levels.on_hand from the stock ledger';

    public function handle(LevelRebuilder $rebuilder): int
    {
        $variant = $this->option('variant');
        $changed = $rebuilder->rebuild(is_numeric($variant) ? (int) $variant : null);

        $this->components->info("Rebuilt {$changed} stock level(s) from the ledger.");

        return self::SUCCESS;
    }
}
