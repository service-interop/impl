<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use RuntimeException;
use ServiceInterop\Interface\ServiceThrowable;
use Throwable;

class ServiceException extends RuntimeException implements ServiceThrowable
{
    /**
     * @param string[] $chain
     */
    public static function aliasCycle(array $chain) : self
    {
        return new self('Service alias cycle: ' . implode(' -> ', $chain));
    }

    public static function aliasedDefinition(string $serviceName) : self
    {
        return new self(
            "Cannot set a definition for '{$serviceName}', which is an alias",
        );
    }

    public static function cannotBuild(
        string $serviceName,
        string $reason,
        ?Throwable $previous = null,
    ) : self
    {
        return new self(
            "Cannot build service '{$serviceName}': {$reason}",
            0,
            $previous,
        );
    }

    public static function invalidLifetime(string $lifetime) : self
    {
        return new self("Invalid service lifetime: '{$lifetime}'");
    }

    public static function lifetimeConflict(
        string $serviceName,
        string $current,
        string $lifetime,
    ) : self
    {
        return new self(
            "Service '{$serviceName}' instance is already set as {$current}, not {$lifetime}",
        );
    }

    public static function noClass(string $serviceName) : self
    {
        return new self("No class for service '{$serviceName}'");
    }

    public static function noDefinition(string $serviceName) : self
    {
        return new self("No definition for service '{$serviceName}'");
    }

    public static function noFactory(string $serviceName) : self
    {
        return new self("No factory for service '{$serviceName}'");
    }

    public static function noInstance(string $serviceName) : self
    {
        return new self("No instance for service '{$serviceName}'");
    }

    public static function transientInstance(string $serviceName) : self
    {
        return new self(
            "Cannot set a TRANSIENT instance for service '{$serviceName}'",
        );
    }
}
