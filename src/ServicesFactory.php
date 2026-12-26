<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ServiceInterop\Interface\ServiceRegistry;
use ServiceInterop\Interface\ServiceRegistryFactory;

class ServicesFactory implements ServiceRegistryFactory
{
    /**
     * @inheritdoc
     */
    public function newServiceRegistry() : ServiceRegistry
    {
        return new Services();
    }
}
