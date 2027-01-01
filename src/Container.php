<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use Fiber;
use IocInterop\Interface\IocContainer;
use IocInterop\Interface\IocThrowable;
use ReflectionClass;
use ReflectionFiber;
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
     * @var array<int, array<array-key, non-empty-string>>
     */
    protected array $resolving = [];

    /**
     * The fiber for each fiber's record, held weakly, so that a build can tell
     * whether that fiber is still running beneath the current one.
     *
     * @var array<int, WeakReference<object>>
     */
    protected array $fibers = [];

    public function __construct(protected ServiceRegistry $services)
    {
    }

    public function __clone()
    {
        // a clone starts without the builds its original has in progress
        $this->fibers = [];
        $this->resolving = [];
    }

    public function __wakeup() : void
    {
        // a copy starts without the builds its original had in progress
        $this->fibers = [];
        $this->resolving = [];
    }

    /**
     * @inheritdoc
     */
    public function hasService(string $serviceName) : bool
    {
        $serviceName = $this->services->getAlias($serviceName);

        if ($this->services->hasInstance($serviceName)) {
            return true;
        }

        try {
            $definition = $this->getOrNewDefinition($serviceName);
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
            $finalName = $this->services->getAlias($serviceName);
            return $this->getOrNewService($finalName);
        } catch (IocThrowable $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ContainerException::cannotGetService($serviceName, $e);
        }
    }

    /**
     * Returns the instance set for the service, else a new one.
     *
     * @param non-empty-string $serviceName
     */
    protected function getOrNewService(string $serviceName) : object
    {
        return $this->services->hasInstance($serviceName)
            ? $this->services->getInstance($serviceName)
            : $this->newService($serviceName);
    }

    /**
     * @param non-empty-string $serviceName
     */
    protected function newService(string $serviceName) : object
    {
        $this->startResolving($serviceName);

        try {
            $definition = $this->getOrNewDefinition($serviceName);
            $service = $definition->buildInstance($this);
        } finally {
            $this->stopResolving($serviceName);
        }

        $lifetime = $definition->getLifetime();

        if ($lifetime === ServiceLifetime::TRANSIENT) {
            return $service;
        }

        // the registry would follow the new alias and share under another name
        if ($this->services->hasAlias($serviceName)) {
            throw ContainerException::aliasedDuringBuild($serviceName);
        }

        // another fiber may have set the instance while this one was building it
        if ($this->services->hasInstance($serviceName)) {
            $service = $this->services->getInstance($serviceName);
        }

        $this->services->setInstance($serviceName, $service, $lifetime);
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
            if ($this->isOnCallStack($key)) {
                $building += $resolving;
            }
        }

        if (isset($building[$serviceName])) {
            throw ContainerException::circularDependency(
                [...$this->resolvingPath(), $serviceName],
            );
        }

        $fiber = Fiber::getCurrent();
        $key = spl_object_id($fiber ?? $this);

        // the name is kept as the value too, since '123' becomes an int key
        $this->resolving[$key][$serviceName] = $serviceName;

        if ($fiber !== null) {
            $this->fibers[$key] = WeakReference::create($fiber);
        }
    }

    /**
     * @return list<non-empty-string>
     */
    protected function resolvingPath() : array
    {
        $current = Fiber::getCurrent();
        $depths = [];

        foreach (array_keys($this->resolving) as $key) {
            if ($this->isOnCallStack($key)) {
                $fiber = ($this->fibers[$key] ?? null)?->get();

                $depths[$key] = $current === null
                    ? 0
                    : $this->callDepth($fiber, $current);
            }
        }

        // the outermost build comes first
        arsort($depths);
        $path = [];

        foreach (array_keys($depths) as $key) {
            $path += $this->resolving[$key];
        }

        return array_values($path);
    }

    protected function callDepth(?object $fiber, object $current) : int
    {
        $depth = 0;

        while ($fiber instanceof Fiber && $fiber !== $current) {
            // a fiber waiting on another is paused in its start() or resume() call
            $frame = (new ReflectionFiber($fiber))
                ->getTrace(DEBUG_BACKTRACE_PROVIDE_OBJECT)[0]
                ?? null;

            $fiber = is_array($frame) ? $frame['object'] ?? null : null;
            $depth ++;
        }

        return $depth;
    }

    /**
     * Is the record under the key on the current call stack? The record for
     * this object, kept outside any fiber, is only outside any fiber; a
     * fiber's record is only while that fiber is running, not while it is
     * suspended.
     */
    protected function isOnCallStack(int $key) : bool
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
    protected function getOrNewDefinition(string $serviceName) : ServiceDefinition
    {
        // an unknown name gets a definition that is not retained
        return $this->services->hasDefinition($serviceName)
            ? $this->services->getDefinition($serviceName)
            : $this->services->newDefinition($serviceName);
    }

    protected function isInstantiable(string $class) : bool
    {
        return class_exists($class)
            && (new ReflectionClass($class))->isInstantiable();
    }
}
