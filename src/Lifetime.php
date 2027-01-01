<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ServiceInterop\Interface\ServiceLifetime;

class Lifetime implements ServiceLifetime
{
    public static function assertValid(string $lifetime) : void
    {
        $valid = [self::SCOPED, self::SINGLETON, self::TRANSIENT];

        if (in_array($lifetime, $valid, true)) {
            return;
        }

        throw ServiceException::invalidLifetime($lifetime);
    }
}
