<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use IocInterop\Interface\IocContainer;
use ServiceInterop\Interface\ServiceLifetime;

class LifetimeCheckingContainerFactory extends ContainerFactory
{
    /**
     * @inheritdoc
     */
    public function newContainer() : IocContainer
    {
        // each container starts a new scope; containers share the registry
        $this->services->unsetInstances(ServiceLifetime::SCOPED);
        return new LifetimeCheckingContainer($this->services);
    }
}
