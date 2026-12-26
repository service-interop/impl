<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Interface\ServiceLifetime;

class LifetimeCheckingContainerFactoryTest extends \PHPUnit\Framework\TestCase
{
    public function testNewContainerStartsANewScope() : void
    {
        $services = new Services();
        $services->setInstance('user', new FakeService(), ServiceLifetime::SCOPED);
        $factory = new LifetimeCheckingContainerFactory($services);

        $this->assertInstanceOf(
            LifetimeCheckingContainer::class,
            $factory->newContainer(),
        );

        $this->assertFalse($services->hasInstance('user'));
    }
}
