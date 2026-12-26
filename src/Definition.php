<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use IocInterop\Interface\IocContainer;
use ReflectionClass;
use ServiceInterop\Interface\ServiceDefinition;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceTypeAliases;
use Throwable;

/**
 * @phpstan-import-type service_extender_callable from ServiceTypeAliases
 * @phpstan-import-type service_factory_callable from ServiceTypeAliases
 * @phpstan-import-type service_lifetime_string from ServiceTypeAliases
 * @phpstan-import-type service_name_string from ServiceTypeAliases
 */
class Definition implements ServiceDefinition
{
    /**
     * @var ?service_factory_callable
     */
    protected mixed $factory = null;

    /**
     * @var ?class-string
     */
    protected ?string $class = null;

    /**
     * @var list<service_extender_callable>
     */
    protected array $extenders = [];

    /**
     * @var service_lifetime_string
     */
    protected string $lifetime = ServiceLifetime::SCOPED;

    /**
     * @param service_name_string $serviceName
     */
    public function __construct(protected readonly string $serviceName)
    {
    }

    /**
     * @inheritdoc
     */
    public function getServiceName() : string
    {
        return $this->serviceName;
    }

    /**
     * @inheritdoc
     */
    public function hasFactory() : bool
    {
        return $this->factory !== null;
    }

    /**
     * @inheritdoc
     */
    public function getFactory() : callable
    {
        return $this->factory
            ?? throw ServiceException::noFactory($this->serviceName);
    }

    /**
     * @inheritdoc
     */
    public function setFactory(callable $factory) : static
    {
        $this->factory = $factory;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function unsetFactory() : static
    {
        $this->factory = null;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function hasClass() : bool
    {
        return $this->class !== null;
    }

    /**
     * @inheritdoc
     */
    public function getClass() : string
    {
        return $this->class ?? throw ServiceException::noClass($this->serviceName);
    }

    /**
     * @inheritdoc
     */
    public function setClass(string $class) : static
    {
        $this->class = $class;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function unsetClass() : static
    {
        $this->class = null;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function hasExtenders() : bool
    {
        return $this->extenders !== [];
    }

    /**
     * @inheritdoc
     */
    public function getExtenders() : array
    {
        return $this->extenders;
    }

    /**
     * @inheritdoc
     */
    public function setExtenders(array $extenders) : static
    {
        $this->extenders = [];

        foreach ($extenders as $extender) {
            $this->addExtender($extender);
        }

        return $this;
    }

    /**
     * @inheritdoc
     */
    public function unsetExtenders() : static
    {
        $this->extenders = [];
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function addExtender(callable $extender) : static
    {
        $this->extenders[] = $extender;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function setLifetime(string $lifetime) : static
    {
        $this->lifetime = Lifetime::validOrThrow($lifetime);
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function getLifetime() : string
    {
        return $this->lifetime;
    }

    /**
     * @inheritdoc
     */
    public function buildInstance(IocContainer $ioc) : object
    {
        $service = $this->instantiate($ioc);

        foreach ($this->getExtenders() as $extender) {
            $result = $this->callExtender($extender, $ioc, $service);

            if ($result === null) {
                continue;
            }

            if (! is_object($result)) {
                throw ServiceException::cannotBuild(
                    $this->serviceName,
                    'extender returned ' . get_debug_type($result),
                );
            }

            $service = $result;
        }

        return $service;
    }

    protected function instantiate(IocContainer $ioc) : object
    {
        if (! $this->hasFactory()) {
            return $this->newInstanceOf(
                $ioc,
                $this->hasClass() ? $this->getClass() : $this->getServiceName(),
            );
        }

        $service = $this->callFactory($this->getFactory(), $ioc);

        if (! is_object($service)) {
            throw ServiceException::cannotBuild(
                $this->serviceName,
                'factory returned ' . get_debug_type($service),
            );
        }

        return $service;
    }

    /**
     * PHP does not enforce the factory's return type, so the result is mixed.
     */
    protected function callFactory(callable $factory, IocContainer $ioc) : mixed
    {
        return $factory($ioc);
    }

    /**
     * Passes copies, so a by-reference parameter cannot replace the service
     * or the container.
     */
    protected function callExtender(
        callable $extender,
        IocContainer $ioc,
        object $service,
    ) : mixed
    {
        return $extender($ioc, $service);
    }

    /**
     * Calls the constructor with no arguments; a subclass can override this
     * to autowire constructor arguments.
     */
    protected function newInstanceOf(IocContainer $ioc, string $class) : object
    {
        if (! class_exists($class)) {
            throw ServiceException::cannotBuild(
                $this->serviceName,
                "'{$class}' is not a class",
            );
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->isInstantiable()) {
            throw ServiceException::cannotBuild(
                $this->serviceName,
                "'{$class}' is not instantiable",
            );
        }

        $constructor = $reflection->getConstructor();

        if ($constructor?->getNumberOfRequiredParameters()) {
            throw ServiceException::cannotBuild(
                $this->serviceName,
                "'{$class}' constructor requires arguments",
            );
        }

        // the engine refuses some classes that reflection calls instantiable
        try {
            return $reflection->newInstance();
        } catch (Throwable $e) {
            // a refusal is created by the newInstance() call above, one frame down
            $depth = count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)) + 1;
            $trace = $e->getTrace();

            $refused = count($trace) === $depth
                && $trace[0]['function'] === 'newInstance'
                && ($trace[1]['function'] ?? null) === __FUNCTION__;

            if ($constructor !== null && ! $refused) {
                throw $e;
            }

            throw ServiceException::cannotBuild(
                $this->serviceName,
                "'{$class}' cannot be instantiated: {$e->getMessage()}",
                $e,
            );
        }
    }
}
