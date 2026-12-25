<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use Fiber;
use IocInterop\Interface\IocContainer;
use IocInterop\Interface\IocThrowable;
use ReflectionClass;
use ServiceInterop\Interface\ServiceDefinition;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceRegistry;
use ServiceInterop\Interface\ServiceThrowable;
use Throwable;
use WeakReference;

class Container implements IocContainer
{
    /**
     * The services being built, in order, for each fiber (or for this object
     * outside any fiber), keyed by object ID.
     *
     * @var array<int, array<array-key, true>>
     */
    protected array $resolving = [];

    /**
     * The fiber for each fiber's record, held weakly, so that a build can tell
     * whether that fiber is still running beneath the current one.
     *
     * @var array<int, WeakReference<object>>
     */
    protected array $fibers = [];

    public function __construct(protected ServiceRegistry $registry)
    {
    }

    public function __clone()
    {
        // a clone starts without the builds its original has in progress
        $this->fibers = [];
        $this->resolving = [];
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

        try {
            $definition = $this->definitionFor($serviceName);
        } catch (ServiceThrowable) {
            // a registry that refuses the name leaves getService() nothing to build
            return false;
        }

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
        $this->startResolving($serviceName);

        try {
            $definition = $this->definitionFor($serviceName);
            $service = $definition->buildInstance($this);
        } finally {
            $this->stopResolving($serviceName);
        }

        $lifetime = $definition->getLifetime();

        if ($lifetime === ServiceLifetime::TRANSIENT) {
            return $service;
        }

        // the registry would follow the new alias and share under another name
        if ($this->registry->hasAlias($serviceName)) {
            throw ContainerException::aliasedDuringBuild($serviceName);
        }

        // another fiber may have set the instance while this one was building it
        if ($this->registry->hasInstance($serviceName)) {
            $service = $this->registry->getInstance($serviceName);
        }

        $this->registry->setInstance($serviceName, $service, $lifetime);
        return $service;
    }

    /**
     * Records the service as being built in this fiber, or throws if a build
     * on the current call stack is already building it.
     *
     * @param non-empty-string $serviceName
     * @throws ContainerException on a circular dependency
     */
    protected function startResolving(string $serviceName) : void
    {
        $building = [];

        foreach ($this->resolving as $key => $resolving) {
            if ($this->onCallStack($key)) {
                $building += $resolving;
            }
        }

        if (isset($building[$serviceName])) {
            throw ContainerException::circularDependency(
                [...array_keys($building), $serviceName],
            );
        }

        $fiber = Fiber::getCurrent();
        $key = spl_object_id($fiber ?? $this);
        $this->resolving[$key][$serviceName] = true;

        if ($fiber !== null) {
            $this->fibers[$key] = WeakReference::create($fiber);
        }
    }

    /**
     * Is the record under the key on the current call stack? The record for
     * this object, kept outside any fiber, is only outside any fiber; a
     * fiber's record is only while that fiber is running, not while it is
     * suspended.
     */
    protected function onCallStack(int $key) : bool
    {
        if ($key === spl_object_id($this)) {
            // an event loop waiting beneath the build runs fibers not part of it
            return Fiber::getCurrent() === null;
        }

        $fiber = ($this->fibers[$key] ?? null)?->get();
        return $fiber instanceof Fiber && $fiber->isRunning();
    }

    /**
     * Removes the service from those being built in this fiber.
     *
     * @param non-empty-string $serviceName
     */
    protected function stopResolving(string $serviceName) : void
    {
        $key = spl_object_id(Fiber::getCurrent() ?? $this);
        unset($this->resolving[$key][$serviceName]);

        if (($this->resolving[$key] ?? []) === []) {
            unset($this->resolving[$key], $this->fibers[$key]);
        }
    }

    /**
     * @param non-empty-string $serviceName
     */
    protected function definitionFor(string $serviceName) : ServiceDefinition
    {
        // an unknown name gets a definition that is not retained
        return $this->registry->hasDefinition($serviceName)
            ? $this->registry->getDefinition($serviceName)
            : $this->registry->newDefinition($serviceName);
    }

    protected function isInstantiable(string $class) : bool
    {
        return class_exists($class)
            && (new ReflectionClass($class))->isInstantiable();
    }
}
