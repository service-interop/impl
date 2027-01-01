<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use Fiber;
use ReflectionClass;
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
    protected function getOrNewService(string $serviceName) : object
    {
        $chain = $this->captiveChain($serviceName);

        try {
            $service = parent::getOrNewService($serviceName);
        } catch (Throwable $e) {
            // a name it cannot build at all fails on its own
            if ($chain === null || ! $this->canBuild($serviceName)) {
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
        if ($this->getServiceLifetime($serviceName) !== ServiceLifetime::SCOPED) {
            return null;
        }

        // a build in another fiber may not retain what this fiber fetches
        $key = spl_object_id(Fiber::getCurrent() ?? $this);
        $path = array_values($this->resolving[$key] ?? []);

        // the innermost SINGLETON is the one that would retain it
        for ($i = count($path) - 1; $i >= 0; $i --) {
            $lifetime = $this->getOrNewDefinition($path[$i])->getLifetime();

            // a SCOPED build nearer than any SINGLETON can retain it
            if ($lifetime === ServiceLifetime::SCOPED) {
                return null;
            }

            if ($lifetime === ServiceLifetime::SINGLETON) {
                $chain = [];

                foreach (array_slice($path, $i) as $name) {
                    $chain[] = "{$name} ("
                        . $this->getOrNewDefinition($name)->getLifetime()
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
     * Can the container build a service it failed to build? This answers as
     * hasService() does for a name with no instance, but from the classes
     * already loaded, so it never runs an autoloader.
     *
     * @param non-empty-string $serviceName
     */
    protected function canBuild(string $serviceName) : bool
    {
        // a failure here would replace the build's own
        try {
            $definition = $this->getOrNewDefinition($serviceName);
        } catch (Throwable) {
            return false;
        }

        if ($definition->hasFactory()) {
            return true;
        }

        $class = $definition->hasClass()
            ? $definition->getClass()
            : $definition->getServiceName();

        // the build ran the autoloader if it reached the class
        return class_exists($class, false)
            && (new ReflectionClass($class))->isInstantiable();
    }

    /**
     * Returns the lifetime a fetch of the service would have.
     *
     * @param non-empty-string $serviceName
     */
    protected function getServiceLifetime(string $serviceName) : string
    {
        return $this->services->hasInstance($serviceName)
            ? $this->services->getInstanceLifetime($serviceName)
            : $this->getOrNewDefinition($serviceName)->getLifetime();
    }
}
