<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use Fiber;
use ReflectionClass;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceThrowable;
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

        if ($chain === null) {
            return parent::serviceFor($serviceName);
        }

        // notes each class the build asks the autoloaders for
        $requested = [];
        $note = function (string $class) use (&$requested) : void {
            $requested[strtolower($class)] = true;
        };

        spl_autoload_register($note, true, true);

        try {
            parent::serviceFor($serviceName);
        } catch (Throwable $e) {
            // a name it cannot build at all fails on its own
            if (! $this->canBuild($serviceName, $requested)) {
                throw $e;
            }

            throw ContainerException::captiveDependency($chain, $e);
        } finally {
            spl_autoload_unregister($note);
        }

        throw ContainerException::captiveDependency($chain);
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
     * Can the container build a service it failed to build? This answers as
     * hasService() does for a name with no instance, without autoloading a
     * class that the failed build already asked the autoloaders for.
     *
     * @param non-empty-string $serviceName
     * @param array<string, true> $requested the classes the build asked for
     */
    protected function canBuild(string $serviceName, array $requested) : bool
    {
        try {
            $definition = $this->definitionFor($serviceName);
        } catch (ServiceThrowable) {
            return false;
        }

        if ($definition->hasFactory()) {
            return true;
        }

        $class = $definition->hasClass()
            ? $definition->getClass()
            : $definition->getServiceName();

        $autoload = ! isset($requested[strtolower(ltrim($class, '\\'))]);

        return class_exists($class, $autoload)
            && (new ReflectionClass($class))->isInstantiable();
    }

    /**
     * Returns the lifetime a fetch of the service would have.
     *
     * @param non-empty-string $serviceName
     */
    protected function lifetimeOf(string $serviceName) : string
    {
        return $this->services->hasInstance($serviceName)
            ? $this->services->getInstanceLifetime($serviceName)
            : $this->definitionFor($serviceName)->getLifetime();
    }
}
