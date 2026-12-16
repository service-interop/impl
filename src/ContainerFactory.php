<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use IocInterop\Interface\IocContainer;
use IocInterop\Interface\IocContainerFactory;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceProvider;
use ServiceInterop\Interface\ServiceRegistry;

class ContainerFactory implements IocContainerFactory
{
    public function __construct(
        protected ServiceRegistry $registry,
        ServiceProvider ...$providers,
    ) {
        foreach ($providers as $provider) {
            $provider->registerServices($this->registry);
        }
    }

    /**
     * @inheritdoc
     */
    public function newContainer() : IocContainer
    {
        // each container starts a new scope; containers share the registry
        $this->registry->unsetInstances(ServiceLifetime::SCOPED);
        return new Container($this->registry);
    }
}
