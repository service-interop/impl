<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ServiceInterop\Interface\ServiceLifetime;

/**
 * A container that throws when a SINGLETON being built fetches a SCOPED
 * service, which the SINGLETON would then retain past its scope.
 */
class LifetimeCheckingContainer extends Container
{
    /**
     * The captive dependency found during each build in progress, thrown
     * again when that build ends, so a factory that catches it still fails.
     *
     * @var array<array-key, ContainerException>
     */
    protected array $captives = [];

    public function __clone()
    {
        parent::__clone();
        $this->captives = [];
    }

    public function __wakeup() : void
    {
        parent::__wakeup();
        $this->captives = [];
    }

    /**
     * @param non-empty-string $serviceName
     */
    protected function serviceFor(string $serviceName) : object
    {
        $this->checkLifetime($serviceName);
        return parent::serviceFor($serviceName);
    }

    /**
     * Throws if a SINGLETON being built would retain this SCOPED service.
     *
     * @param non-empty-string $serviceName
     */
    protected function checkLifetime(string $serviceName) : void
    {
        // a name it cannot build fails on its own when the build starts
        if (
            ! $this->hasService($serviceName)
            || $this->lifetimeOf($serviceName) !== ServiceLifetime::SCOPED
        ) {
            return;
        }

        $path = $this->resolvingPath();

        // the innermost SINGLETON is the one that would retain it
        for ($i = count($path) - 1; $i >= 0; $i --) {
            $lifetime = $this->definitionFor($path[$i])->getLifetime();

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

                $e = ContainerException::captiveDependency($chain);

                foreach ($path as $name) {
                    $this->captives[$name] = $e;
                }

                throw $e;
            }
        }
    }

    /**
     * @param non-empty-string $serviceName
     */
    protected function stopResolving(string $serviceName) : void
    {
        parent::stopResolving($serviceName);

        if (isset($this->captives[$serviceName])) {
            $e = $this->captives[$serviceName];
            unset($this->captives[$serviceName]);
            throw $e;
        }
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
