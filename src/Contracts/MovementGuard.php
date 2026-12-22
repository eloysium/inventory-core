<?php

namespace Eloysium\Inventory\Contracts;

use Eloysium\Inventory\Ledger\MovementBatch;

/**
 * A business rule that can veto a posting (spec §9.2).
 *
 * Register implementations with the container tag:
 *
 *     $this->app->tag([MyGuard::class], MovementGuard::TAG);
 *
 * Guards run inside the posting transaction, after line validation and
 * before any row is written or stock is locked. Throw an InventoryException
 * to refuse the batch.
 */
interface MovementGuard
{
    public const TAG = 'inventory.movement_guards';

    public function check(MovementBatch $batch): void;
}
