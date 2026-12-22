<?php

namespace Eloysium\Inventory\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUlids;

/**
 * Integer primary key plus a separate public `ulid` column, used for routes and APIs.
 */
trait HasPublicUlid
{
    use HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
