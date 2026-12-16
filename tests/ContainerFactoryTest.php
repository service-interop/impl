<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use IocInterop\Interface\IocContainer;
use ServiceInterop\Impl\Fake\FakeProvider;
use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceRegistry;

class ContainerFactoryTest extends \PHPUnit\Framework\TestCase
{
    public function testProvidersRegisterOnceInOrder() : void
    {
        $order = [];

        $first = new FakeProvider(
            function (ServiceRegistry $services) use (&$order) : void {
                $order[] = 'first';
            },
        );

        $second = new FakeProvider(
            function (ServiceRegistry $services) use (&$order) : void {
                $order[] = 'second';
            },
        );

        $factory = new ContainerFactory(new Registry(), $first, $second);
        $factory->newContainer();
        $factory->newContainer();

        $this->assertSame(['first', 'second'], $order);
    }

    public function testNewContainerReturnsNewInstance() : void
    {
        $factory = new ContainerFactory(new Registry());
        $first = $factory->newContainer();
        $second = $factory->newContainer();

        $this->assertInstanceOf(Container::class, $first);
        $this->assertNotSame($first, $second);
    }

    public function testNewContainerUsesProvidedServices() : void
    {
        $provider = new FakeProvider(
            function (ServiceRegistry $services) : void {
                $services->getDefinition('foo')
                    ->setFactory(
                        fn (IocContainer $ioc) : FakeService => new FakeService(),
                    );
            },
        );

        $factory = new ContainerFactory(new Registry(), $provider);

        $this->assertInstanceOf(
            FakeService::class,
            $factory->newContainer()->getService('foo'),
        );
    }

    public function testNewContainerClearsScopedAndKeepsSingleton() : void
    {
        $provider = new FakeProvider(
            function (ServiceRegistry $services) : void {
                $services->getDefinition('scoped')
                    ->setFactory(
                        fn (IocContainer $ioc) : FakeService => new FakeService(),
                    );

                $services->getDefinition('singleton')
                    ->setFactory(
                        fn (IocContainer $ioc) : FakeService => new FakeService(),
                    )
                    ->setLifetime(ServiceLifetime::SINGLETON);
            },
        );

        $factory = new ContainerFactory(new Registry(), $provider);

        $ioc = $factory->newContainer();
        $scoped = $ioc->getService('scoped');
        $singleton = $ioc->getService('singleton');
        $this->assertSame($scoped, $ioc->getService('scoped'));

        $ioc = $factory->newContainer();
        $this->assertNotSame($scoped, $ioc->getService('scoped'));
        $this->assertSame($singleton, $ioc->getService('singleton'));
    }

    public function testFirstContainerClearsScopedInstancesProvidersSet() : void
    {
        $provider = new FakeProvider(
            function (ServiceRegistry $services) : void {
                $services->setInstance(
                    'scoped',
                    new FakeService(),
                    ServiceLifetime::SCOPED,
                );

                $services->setInstance(
                    'singleton',
                    new FakeService(),
                    ServiceLifetime::SINGLETON,
                );
            },
        );

        $registry = new Registry();
        $factory = new ContainerFactory($registry, $provider);
        $ioc = $factory->newContainer();
        $this->assertFalse($registry->hasInstance('scoped'));
        $this->assertFalse($ioc->hasService('scoped'));
        $this->assertTrue($ioc->hasService('singleton'));
    }
}
