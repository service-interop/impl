<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceTypeAliases;

/**
 * @phpstan-import-type service_lifetime_string from ServiceTypeAliases
 */
class Lifetime implements ServiceLifetime
{
    /**
     * @return service_lifetime_string
     */
    public static function validOrThrow(string $lifetime) : string
    {
        return match ($lifetime) {
            self::SCOPED, self::SINGLETON, self::TRANSIENT => $lifetime,
            default => throw ServiceException::invalidLifetime($lifetime),
        };
    }
}
