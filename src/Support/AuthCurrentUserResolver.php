<?php

namespace Eloysium\Inventory\Support;

use Eloysium\Inventory\Contracts\CurrentUserResolver;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

final class AuthCurrentUserResolver implements CurrentUserResolver
{
    public function __construct(private readonly AuthFactory $auth) {}

    public function id(): int|string|null
    {
        /** @var int|string|null */
        return $this->auth->guard()->id();
    }
}
