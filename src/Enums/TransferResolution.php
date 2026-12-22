<?php

namespace Eloysium\Inventory\Enums;

/** What happens to stock shipped but not received. */
enum TransferResolution: string
{
    /** Back to the source location. */
    case Return = 'return';

    /** Written off to Inventory Adjustment, with a reason. */
    case Loss = 'loss';
}
