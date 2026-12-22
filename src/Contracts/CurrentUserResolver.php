<?php

namespace Eloysium\Inventory\Contracts;

interface CurrentUserResolver
{
    /** Id of the user performing the operation, or null for system/queue work. */
    public function id(): int|string|null;
}
