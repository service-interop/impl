<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Interface\ServiceLifetime;

class RegistryFactoryTest extends \PHPUnit\Framework\TestCase
{
    public function testNewServiceRegistryReturnsNewEmptyInstance() : void
    {
        $factory = new RegistryFactory();
        $first = $factory->newServiceRegistry();
        $first->setInstance('foo', new FakeService(), ServiceLifetime::SINGLETON);

        $second = $factory->newServiceRegistry();

        $this->assertInstanceOf(Registry::class, $second);
        $this->assertNotSame($first, $second);
        $this->assertFalse($second->hasInstance('foo'));
    }
}
