<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use IocInterop\Interface\IocThrowable;
use RuntimeException;
use Throwable;

class ContainerException extends RuntimeException implements IocThrowable
{
    public static function cannotGetService(
        string $serviceName,
        Throwable $previous,
    ) : self
    {
        return new self(
            "Cannot get service '{$serviceName}': {$previous->getMessage()}",
            previous: $previous,
        );
    }

    public static function aliasedDuringBuild(string $serviceName) : self
    {
        return new self(
            "Service '{$serviceName}' became an alias while it was being built",
        );
    }

    /**
     * @param string[] $chain
     */
    public static function captiveDependency(
        array $chain,
        ?Throwable $previous = null,
    ) : self
    {
        return new self(
            'Captive service dependency: ' . implode(' -> ', $chain),
            0,
            $previous,
        );
    }

    /**
     * @param array<array-key> $chain
     */
    public static function circularDependency(array $chain) : self
    {
        return new self('Circular service dependency: ' . implode(' -> ', $chain));
    }
}
