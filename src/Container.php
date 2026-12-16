<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use IocInterop\Interface\IocContainer;
use IocInterop\Interface\IocThrowable;
use ReflectionClass;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceRegistry;
use Throwable;

class Container implements IocContainer
{
    /**
     * @var array<array-key, true>
     */
    protected array $resolving = [];

    public function __construct(protected ServiceRegistry $registry)
    {
    }

    /**
     * @inheritdoc
     */
    public function hasService(string $serviceName) : bool
    {
        $serviceName = $this->finalName($serviceName);

        if ($this->registry->hasInstance($serviceName)) {
            return true;
        }

        if (! $this->registry->hasDefinition($serviceName)) {
            return $this->isInstantiable($serviceName);
        }

        $definition = $this->registry->getDefinition($serviceName);

        if ($definition->hasFactory()) {
            return true;
        }

        return $this->isInstantiable(
            $definition->hasClass()
                ? $definition->getClass()
                : $definition->getServiceName(),
        );
    }

    /**
     * @inheritdoc
     */
    public function getService(string $serviceName) : object
    {
        try {
            $finalName = $this->finalName($serviceName);

            return $this->registry->hasInstance($finalName)
                ? $this->registry->getInstance($finalName)
                : $this->newService($finalName);
        } catch (IocThrowable $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ContainerException::cannotGetService($serviceName, $e);
        }
    }

    /**
     * @param non-empty-string $serviceName
     * @return non-empty-string
     */
    protected function finalName(string $serviceName) : string
    {
        return $this->registry->hasAlias($serviceName)
            ? $this->registry->getAlias($serviceName)
            : $serviceName;
    }

    /**
     * @param non-empty-string $serviceName
     */
    protected function newService(string $serviceName) : object
    {
        if (isset($this->resolving[$serviceName])) {
            throw ContainerException::circularDependency(
                [...array_keys($this->resolving), $serviceName],
            );
        }

        // an unknown name gets a definition that is not retained
        $definition = $this->registry->hasDefinition($serviceName)
            ? $this->registry->getDefinition($serviceName)
            : $this->registry->newDefinition($serviceName);

        $this->resolving[$serviceName] = true;

        try {
            $service = $definition->buildInstance($this);
        } finally {
            unset($this->resolving[$serviceName]);
        }

        $lifetime = $definition->getLifetime();

        if ($lifetime !== ServiceLifetime::TRANSIENT) {
            $this->registry->setInstance($serviceName, $service, $lifetime);
        }

        return $service;
    }

    protected function isInstantiable(string $class) : bool
    {
        return class_exists($class)
            && (new ReflectionClass($class))->isInstantiable();
    }
}
