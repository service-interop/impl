<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use Fiber;
use ServiceInterop\Interface\ServiceLifetime;
use Throwable;

/**
 * A container that throws when a SINGLETON being built fetches a SCOPED
 * service, which the SINGLETON would then retain past its scope.
 */
class LifetimeCheckingContainer extends Container
{
    /**
     * @param non-empty-string $serviceName
     */
    protected function serviceFor(string $serviceName) : object
    {
        $chain = $this->captiveChain($serviceName);

        try {
            $service = parent::serviceFor($serviceName);
        } catch (Throwable $e) {
            // a name it cannot build at all fails on its own
            if ($chain === null || ! $this->hasService($serviceName)) {
                throw $e;
            }

            throw ContainerException::captiveDependency($chain, $e);
        }

        if ($chain !== null) {
            throw ContainerException::captiveDependency($chain);
        }

        return $service;
    }

    /**
     * Returns the path from the SINGLETON being built that would retain this
     * SCOPED service, or null if none would.
     *
     * @param non-empty-string $serviceName
     * @return ?string[]
     */
    protected function captiveChain(string $serviceName) : ?array
    {
        if ($this->lifetimeOf($serviceName) !== ServiceLifetime::SCOPED) {
            return null;
        }

        // a build in another fiber may not retain what this fiber fetches
        $key = spl_object_id(Fiber::getCurrent() ?? $this);
        $path = array_values($this->resolving[$key] ?? []);

        // the innermost SINGLETON is the one that would retain it
        for ($i = count($path) - 1; $i >= 0; $i --) {
            $lifetime = $this->definitionFor($path[$i])->getLifetime();

            // a SCOPED build nearer than any SINGLETON can retain it
            if ($lifetime === ServiceLifetime::SCOPED) {
                return null;
            }

            if ($lifetime === ServiceLifetime::SINGLETON) {
                $chain = [];

                foreach (array_slice($path, $i) as $name) {
                    $chain[] = "{$name} ("
                        . $this->definitionFor($name)->getLifetime()
                        . ')';
                }

                // a name with neither is built under the default lifetime
                $default = ! $this->services->hasInstance($serviceName)
                    && ! $this->services->hasDefinition($serviceName);

                $chain[] = "{$serviceName} ("
                    . ServiceLifetime::SCOPED
                    . ($default ? ' by default' : '')
                    . ')';

                return $chain;
            }
        }

        return null;
    }

    /**
     * Returns the lifetime a fetch of the service would have, or null if the
     * registry cannot say.
     *
     * @param non-empty-string $serviceName
     */
    protected function lifetimeOf(string $serviceName) : ?string
    {
        if (! $this->services->hasInstance($serviceName)) {
            return $this->definitionFor($serviceName)->getLifetime();
        }

        // the interface gives no way to ask an instance's lifetime
        return $this->services instanceof Services
            ? $this->services->getLifetime($serviceName)
            : null;
    }
}
