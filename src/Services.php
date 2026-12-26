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
class Services implements ServiceRegistry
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
        return isset($this->instances[$this->getAlias($serviceName)]);
    }

    /**
     * @inheritdoc
     */
    public function getInstance(string $serviceName) : object
    {
        $serviceName = $this->getAlias($serviceName);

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
        $serviceName = $this->getAlias($serviceName);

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
        $serviceName = $this->getAlias($serviceName);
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

    /**
     * Returns the lifetime of the instance set for the service, else that of
     * its definition, else null.
     *
     * @param service_name_string $serviceName
     * @return ?service_lifetime_string
     */
    public function getLifetime(string $serviceName) : ?string
    {
        $serviceName = $this->getAlias($serviceName);

        if (isset($this->lifetimes[$serviceName])) {
            return $this->lifetimes[$serviceName];
        }

        return isset($this->definitions[$serviceName])
            ? $this->definitions[$serviceName]->getLifetime()
            : null;
    }

    public function hasDefinition(string $serviceName) : bool
    {
        return isset($this->definitions[$this->getAlias($serviceName)]);
    }

    /**
     * @inheritdoc
     */
    public function getDefinition(string $serviceName) : ServiceDefinition
    {
        $serviceName = $this->getAlias($serviceName);

        return $this->definitions[$serviceName]
            ?? throw ServiceException::noDefinition($serviceName);
    }

    /**
     * @inheritdoc
     */
    public function newDefinition(string $serviceName) : ServiceDefinition
    {
        return new Definition($this->getAlias($serviceName));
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
        unset($this->definitions[$this->getAlias($serviceName)]);
    }

    /**
     * @inheritdoc
     */
    public function definition(string $serviceName) : ServiceDefinition
    {
        if (! $this->hasDefinition($serviceName)) {
            $this->setDefinition($this->newDefinition($serviceName));
        }

        return $this->getDefinition($serviceName);
    }

    /**
     * @inheritdoc
     */
    public function hasAlias(string $from) : bool
    {
        return isset($this->aliases[$from]);
    }

    /**
     * @inheritdoc
     */
    public function getAlias(string $from) : string
    {
        $target = $from;

        // setAlias() refuses cycles, so the chain ends
        while (isset($this->aliases[$target])) {
            $target = $this->aliases[$target];
        }

        return $target;
    }

    /**
     * @inheritdoc
     */
    public function setAlias(string $from, string $to) : void
    {
        $chain = [$from, $to];
        $next = $to;

        while ($next !== $from && isset($this->aliases[$next])) {
            $next = $this->aliases[$next];
            $chain[] = $next;
        }

        if ($next === $from) {
            throw ServiceException::aliasCycle($chain);
        }

        if (! $this->hasAlias($from)) {
            $this->unsetInstance($from);
            $this->unsetDefinition($from);
        }

        $this->aliases[$from] = $to;
    }

    /**
     * @inheritdoc
     */
    public function unsetAlias(string $from) : void
    {
        unset($this->aliases[$from]);
    }
}
