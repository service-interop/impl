<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use IocInterop\Interface\IocContainer;
use IocInterop\Interface\IocThrowable;
use RuntimeException;
use ServiceInterop\Impl\Fake\FakeAbstractService;
use ServiceInterop\Impl\Fake\FakeDecorator;
use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Impl\Fake\FakeSubService;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceThrowable;

class ContainerTest extends \PHPUnit\Framework\TestCase
{
    protected Registry $registry;

    protected Container $container;

    protected function setUp() : void
    {
        $this->registry = new Registry();
        $this->container = new Container($this->registry);
    }

    public function testGetServiceReturnsSetInstance() : void
    {
        $service = new FakeService();
        $this->registry->setInstance('foo', $service, ServiceLifetime::SINGLETON);
        $this->assertSame($service, $this->container->getService('foo'));
    }

    public function testGetServiceFollowsAliases() : void
    {
        $service = new FakeService();

        $this->registry
            ->setInstance(FakeService::class, $service, ServiceLifetime::SCOPED);

        $this->registry->setAlias('bar', FakeService::class);
        $this->registry->setAlias('foo', 'bar');
        $this->assertSame($service, $this->container->getService('foo'));
    }

    public function testGetServicePassesTheContainerToTheFactory() : void
    {
        $received = null;

        $this->registry->getDefinition('foo')->setFactory(
            function (IocContainer $ioc) use (&$received) : FakeService {
                $received = $ioc;
                return new FakeService();
            },
        );

        $this->container->getService('foo');
        $this->assertSame($this->container, $received);
    }

    public function testGetServiceSharesScopedByDefault() : void
    {
        $this->registry
            ->getDefinition('foo')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService());

        $first = $this->container->getService('foo');
        $this->assertSame($first, $this->container->getService('foo'));

        $this->registry->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertNotSame($first, $this->container->getService('foo'));
    }

    public function testGetServiceSharesSingleton() : void
    {
        $this->registry
            ->getDefinition('foo')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService())
            ->setLifetime(ServiceLifetime::SINGLETON);

        $first = $this->container->getService('foo');
        $this->registry->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertSame($first, $this->container->getService('foo'));
    }

    public function testGetServiceDoesNotShareTransient() : void
    {
        $this->registry
            ->getDefinition('foo')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService())
            ->setLifetime(ServiceLifetime::TRANSIENT);

        $first = $this->container->getService('foo');
        $this->assertNotSame($first, $this->container->getService('foo'));
        $this->assertFalse($this->registry->hasInstance('foo'));
    }

    public function testGetServiceSharesUnderTheFinalAlias() : void
    {
        $this->registry->setAlias('foo', FakeService::class);
        $service = $this->container->getService('foo');
        $this->assertTrue($this->registry->hasInstance(FakeService::class));
        $this->assertFalse($this->registry->hasInstance('foo'));

        $this->assertSame(
            $service,
            $this->container->getService(FakeService::class),
        );
    }

    public function testGetServiceBuildsAnUndefinedClass() : void
    {
        $service = $this->container->getService(FakeService::class);
        $this->assertInstanceOf(FakeService::class, $service);

        $this->assertSame(
            $service,
            $this->container->getService(FakeService::class),
        );
    }

    public function testGetServiceUnknown() : void
    {
        try {
            $this->container->getService('db.replica');
            $this->fail('Expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertInstanceOf(ServiceThrowable::class, $e->getPrevious());
        }

        // the failed lookup leaves no definition behind
        $this->assertFalse($this->registry->hasDefinition('db.replica'));
    }

    public function testGetServiceWrapsFactoryFailure() : void
    {
        $failure = new RuntimeException('factory failed');

        $this->registry
            ->getDefinition('foo')
            ->setFactory(fn (IocContainer $ioc) : object => throw $failure);

        try {
            $this->container->getService('foo');
            $this->fail('Expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame($failure, $e->getPrevious());
        }
    }

    public function testGetServiceWrapsLifetimeConflict() : void
    {
        // the factory sets an instance under another lifetime than the definition's
        $this->registry->getDefinition('foo')->setFactory(
            function (IocContainer $ioc) : FakeService {
                $service = new FakeService();

                $this->registry
                    ->setInstance('foo', $service, ServiceLifetime::SINGLETON);

                return $service;
            },
        );

        $this->expectException(IocThrowable::class);
        $this->container->getService('foo');
    }

    public function testGetServicePassesIocThrowableThrough() : void
    {
        $this->registry
            ->getDefinition('foo')
            ->setFactory(
                fn (IocContainer $ioc) : object => $ioc->getService('db.replica'),
            );

        try {
            $this->container->getService('foo');
            $this->fail('Expected an IocThrowable');
        } catch (IocThrowable $e) {
            // the dependency's own exception, not wrapped again
            $this->assertStringStartsWith(
                "Cannot get service 'db.replica'",
                $e->getMessage(),
            );
        }
    }

    public function testGetServiceDetectsCircularDependency() : void
    {
        $this->registry
            ->getDefinition('foo')
            ->setFactory(
                fn (IocContainer $ioc) : object => $ioc->getService('bar'),
            );

        $this->registry
            ->getDefinition('bar')
            ->setFactory(
                fn (IocContainer $ioc) : object => $ioc->getService('foo'),
            );

        try {
            $this->container->getService('foo');
            $this->fail('Expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertStringContainsString(
                'foo -> bar -> foo',
                $e->getMessage(),
            );
        }

        // the failure leaves no service marked as resolving
        $this->registry
            ->getDefinition('bar')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService());

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('foo'),
        );
    }

    public function testGetServiceNumericName() : void
    {
        $this->registry
            ->getDefinition('123')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService());

        $this->registry->setAlias('456', '123');

        $service = $this->container->getService('456');
        $this->assertSame($service, $this->container->getService('123'));
        $this->assertTrue($this->container->hasService('456'));
    }

    public function testHasServiceForInstance() : void
    {
        $this->registry
            ->setInstance('foo', new FakeService(), ServiceLifetime::SCOPED);

        $this->registry->setAlias('bar', 'foo');
        $this->assertTrue($this->container->hasService('foo'));
        $this->assertTrue($this->container->hasService('bar'));
    }

    public function testHasServiceForFactoryDoesNotBuild() : void
    {
        $calls = 0;

        $this->registry->getDefinition('foo')->setFactory(
            function (IocContainer $ioc) use (&$calls) : FakeService {
                $calls ++;
                return new FakeService();
            },
        );

        $this->assertTrue($this->container->hasService('foo'));
        $this->assertSame(0, $calls);
        $this->assertFalse($this->registry->hasInstance('foo'));
    }

    public function testHasServiceForClasses() : void
    {
        // instantiable classes, defined or not
        $this->assertTrue($this->container->hasService(FakeService::class));
        $this->registry->getDefinition('foo')->setClass(FakeSubService::class);
        $this->assertTrue($this->container->hasService('foo'));

        // a constructor with required arguments might be autowired by a subclass
        $this->assertTrue($this->container->hasService(FakeDecorator::class));

        // building these fails under any conforming definition
        $this->assertFalse(
            $this->container->hasService(FakeAbstractService::class),
        );

        $this->assertFalse($this->container->hasService(ServiceThrowable::class));
        $this->assertFalse($this->container->hasService(ServiceLifetime::class));
        $this->registry->getDefinition('bar');
        $this->assertFalse($this->container->hasService('bar'));
    }

    public function testHasServiceForDefinitionUnderAnotherKey() : void
    {
        // with no class set, the definition's own name is the class
        $this->registry
            ->setDefinition(
                'bar.label',
                $this->registry->newDefinition(FakeService::class),
            );

        $this->registry->setAlias('log', 'bar.label');
        $this->assertTrue($this->container->hasService('bar.label'));
        $this->assertTrue($this->container->hasService('log'));

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('bar.label'),
        );

        $this->registry
            ->setDefinition(
                'baz.label',
                $this->registry->newDefinition(FakeAbstractService::class),
            );

        $this->assertFalse($this->container->hasService('baz.label'));
    }

    public function testHasServiceAgreesWithOverriddenServiceName() : void
    {
        $definition = new class ('not-a-class') extends Definition {
            public function getServiceName() : string
            {
                return FakeService::class;
            }
        };

        $this->registry->setDefinition('foo', $definition);
        $this->assertTrue($this->container->hasService('foo'));

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('foo'),
        );
    }

    public function testHasServiceUnknownLeavesNoDefinition() : void
    {
        $this->assertFalse($this->container->hasService('db.replica'));
        $this->assertFalse($this->registry->hasDefinition('db.replica'));

        $this->registry->setAlias('foo', 'db.replica');
        $this->assertFalse($this->container->hasService('foo'));
    }
}
