<?php

namespace Eloysium\Inventory\Contracts;

interface NumberGenerator
{
    /** Return the next number for a sequence key, e.g. "adjustment" -> "ADJ-000001". */
    public function next(string $key): string;
}
