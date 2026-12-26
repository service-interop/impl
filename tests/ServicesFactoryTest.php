<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Interface\ServiceLifetime;

class ServicesFactoryTest extends \PHPUnit\Framework\TestCase
{
    public function testNewServiceRegistryReturnsNewEmptyInstance() : void
    {
        $factory = new ServicesFactory();
        $first = $factory->newServiceRegistry();
        $first->setInstance('foo', new FakeService(), ServiceLifetime::SINGLETON);

        $second = $factory->newServiceRegistry();

        $this->assertInstanceOf(Services::class, $second);
        $this->assertNotSame($first, $second);
        $this->assertFalse($second->hasInstance('foo'));
    }
}
