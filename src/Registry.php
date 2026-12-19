<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ServiceInterop\Interface\ServiceDefinition;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceRegistry;
use ServiceInterop\Interface\ServiceTypeAliases;

/**
 * @phpstan-import-type service_lifetime_string from ServiceTypeAliases
 * @phpstan-import-type service_name_string from ServiceTypeAliases
 */
class Registry implements ServiceRegistry
{
    /**
     * @var array<array-key, service_name_string>
     */
    protected array $aliases = [];

    /**
     * @var array<array-key, ServiceDefinition>
     */
    protected array $definitions = [];

    /**
     * @var array<array-key, object>
     */
    protected array $instances = [];

    /**
     * @var array<array-key, service_lifetime_string>
     */
    protected array $lifetimes = [];

    /**
     * @inheritdoc
     */
    public function hasInstance(string $serviceName) : bool
    {
        return isset($this->instances[$this->finalName($serviceName)]);
    }

    /**
     * @inheritdoc
     */
    public function getInstance(string $serviceName) : object
    {
        $serviceName = $this->finalName($serviceName);

        return $this->instances[$serviceName]
            ?? throw ServiceException::noInstance($serviceName);
    }

    /**
     * @inheritdoc
     */
    public function setInstance(
        string $serviceName,
        object $instance,
        string $lifetime,
    ) : void
    {
        $serviceName = $this->finalName($serviceName);

        if ($lifetime === ServiceLifetime::TRANSIENT) {
            throw ServiceException::transientInstance($serviceName);
        }

        $lifetime = Lifetime::validOrThrow($lifetime);
        $current = $this->lifetimes[$serviceName] ?? $lifetime;

        if ($current !== $lifetime) {
            throw ServiceException::lifetimeConflict(
                $serviceName,
                $current,
                $lifetime,
            );
        }

        $this->instances[$serviceName] = $instance;
        $this->lifetimes[$serviceName] = $lifetime;
    }

    /**
     * @inheritdoc
     */
    public function unsetInstance(string $serviceName) : void
    {
        $serviceName = $this->finalName($serviceName);
        unset($this->instances[$serviceName], $this->lifetimes[$serviceName]);
    }

    /**
     * @inheritdoc
     */
    public function unsetInstances(string $lifetime) : void
    {
        foreach ($this->lifetimes as $serviceName => $instanceLifetime) {
            if ($instanceLifetime === $lifetime) {
                unset(
                    $this->instances[$serviceName],
                    $this->lifetimes[$serviceName],
                );
            }
        }
    }

    /**
     * @inheritdoc
     */
    public function hasDefinition(string $serviceName) : bool
    {
        return isset($this->definitions[$this->finalName($serviceName)]);
    }

    /**
     * @inheritdoc
     */
    public function getDefinition(string $serviceName) : ServiceDefinition
    {
        $serviceName = $this->finalName($serviceName);

        return $this->definitions[$serviceName] ??= $this->newDefinition(
            $serviceName,
        );
    }

    /**
     * @inheritdoc
     */
    public function newDefinition(string $serviceName) : ServiceDefinition
    {
        return new Definition($this->finalName($serviceName));
    }

    /**
     * @inheritdoc
     */
    public function setDefinition(ServiceDefinition $definition) : void
    {
        $serviceName = $definition->getServiceName();

        if ($this->hasAlias($serviceName)) {
            throw ServiceException::aliasedDefinition($serviceName);
        }

        $this->definitions[$serviceName] = $definition;
    }

    /**
     * @inheritdoc
     */
    public function unsetDefinition(string $serviceName) : void
    {
        unset($this->definitions[$this->finalName($serviceName)]);
    }

    /**
     * @inheritdoc
     */
    public function hasAlias(string $serviceName) : bool
    {
        return isset($this->aliases[$serviceName]);
    }

    /**
     * @inheritdoc
     */
    public function getAlias(string $serviceName) : string
    {
        $alias = $this->aliases[$serviceName]
            ?? throw ServiceException::noAlias($serviceName);

        // setAlias() refuses cycles, so the chain ends
        while (isset($this->aliases[$alias])) {
            $alias = $this->aliases[$alias];
        }

        return $alias;
    }

    /**
     * @inheritdoc
     */
    public function setAlias(string $serviceName, string $alias) : void
    {
        $chain = [$serviceName, $alias];
        $next = $alias;

        while ($next !== $serviceName && isset($this->aliases[$next])) {
            $next = $this->aliases[$next];
            $chain[] = $next;
        }

        if ($next === $serviceName) {
            throw ServiceException::aliasCycle($chain);
        }

        if (! $this->hasAlias($serviceName)) {
            $this->unsetInstance($serviceName);
            $this->unsetDefinition($serviceName);
        }

        $this->aliases[$serviceName] = $alias;
    }

    /**
     * @inheritdoc
     */
    public function unsetAlias(string $serviceName) : void
    {
        unset($this->aliases[$serviceName]);
    }

    /**
     * @param non-empty-string $serviceName
     * @return non-empty-string
     */
    protected function finalName(string $serviceName) : string
    {
        return $this->hasAlias($serviceName)
            ? $this->getAlias($serviceName)
            : $serviceName;
    }
}
