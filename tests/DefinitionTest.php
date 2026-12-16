<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use IocInterop\Interface\IocContainer;
use RuntimeException;
use ServiceInterop\Impl\Fake\FakeAbstractService;
use ServiceInterop\Impl\Fake\FakeContainer;
use ServiceInterop\Impl\Fake\FakeDecorator;
use ServiceInterop\Impl\Fake\FakeOptionalArgService;
use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Impl\Fake\FakeSubService;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceThrowable;

class DefinitionTest extends \PHPUnit\Framework\TestCase
{
    protected IocContainer $ioc;

    protected function setUp() : void
    {
        $this->ioc = new FakeContainer();
    }

    public function testGetServiceName() : void
    {
        $definition = new Definition('db.replica');
        $this->assertSame('db.replica', $definition->getServiceName());
    }

    public function testFactory() : void
    {
        $definition = new Definition(FakeService::class);
        $this->assertFalse($definition->hasFactory());

        $factory = fn (IocContainer $ioc) : FakeService => new FakeService();
        $this->assertSame($definition, $definition->setFactory($factory));
        $this->assertTrue($definition->hasFactory());
        $this->assertSame($factory, $definition->getFactory());

        $this->assertSame($definition, $definition->unsetFactory());
        $this->assertFalse($definition->hasFactory());
    }

    public function testGetFactoryWithoutFactory() : void
    {
        $definition = new Definition(FakeService::class);
        $this->expectException(ServiceThrowable::class);
        $definition->getFactory();
    }

    public function testClass() : void
    {
        $definition = new Definition(FakeService::class);
        $this->assertFalse($definition->hasClass());

        $this->assertSame(
            $definition,
            $definition->setClass(FakeSubService::class),
        );

        $this->assertTrue($definition->hasClass());
        $this->assertSame(FakeSubService::class, $definition->getClass());

        $this->assertSame($definition, $definition->unsetClass());
        $this->assertFalse($definition->hasClass());
    }

    public function testGetClassWithoutClass() : void
    {
        $definition = new Definition(FakeService::class);
        $this->expectException(ServiceThrowable::class);
        $definition->getClass();
    }

    public function testExtenders() : void
    {
        $definition = new Definition(FakeService::class);
        $this->assertFalse($definition->hasExtenders());
        $this->assertSame([], $definition->getExtenders());

        $one = fn (IocContainer $ioc, FakeService $service) => null;
        $two = fn (IocContainer $ioc, FakeService $service) => null;
        $three = fn (IocContainer $ioc, FakeService $service) => null;

        $this->assertSame($definition, $definition->addExtender($one));
        $this->assertSame($definition, $definition->addExtender($two));
        $this->assertTrue($definition->hasExtenders());
        $this->assertSame([$one, $two], $definition->getExtenders());

        $this->assertSame($definition, $definition->setExtenders([$three]));
        $this->assertSame([$three], $definition->getExtenders());

        $this->assertSame($definition, $definition->unsetExtenders());
        $this->assertFalse($definition->hasExtenders());
        $this->assertSame([], $definition->getExtenders());
    }

    public function testSetExtendersReindexes() : void
    {
        $definition = new Definition(FakeService::class);
        $one = fn (IocContainer $ioc, FakeService $service) => null;
        $two = fn (IocContainer $ioc, FakeService $service) => null;
        $definition->setExtenders(['b' => $one, 'a' => $two]);
        $this->assertSame([$one, $two], $definition->getExtenders());
    }

    public function testLifetimeDefaultsToScoped() : void
    {
        $definition = new Definition(FakeService::class);
        $this->assertSame(ServiceLifetime::SCOPED, $definition->getLifetime());
    }

    public function testSetLifetime() : void
    {
        $definition = new Definition(FakeService::class);

        foreach ([
            ServiceLifetime::SINGLETON,
            ServiceLifetime::TRANSIENT,
            ServiceLifetime::SCOPED,
        ] as $lifetime) {
            $this->assertSame($definition, $definition->setLifetime($lifetime));
            $this->assertSame($lifetime, $definition->getLifetime());
        }
    }

    public function testSetLifetimeInvalid() : void
    {
        $definition = new Definition(FakeService::class);
        $this->expectException(ServiceThrowable::class);

        /** @phpstan-ignore argument.type (intentionally invalid lifetime) */
        $definition->setLifetime('scoped');
    }

    public function testBuildWithFactoryPassesOnlyTheContainer() : void
    {
        $received = null;
        $definition = new Definition('db.replica');

        $definition->setFactory(
            function (mixed ...$args) use (&$received) : FakeService {
                $received = $args;
                return new FakeService();
            },
        );

        $service = $definition->buildInstance($this->ioc);

        $this->assertInstanceOf(FakeService::class, $service);
        $this->assertSame([$this->ioc], $received);
    }

    public function testBuildWithFactoryPrecedesClass() : void
    {
        $definition = new Definition(FakeService::class);
        $definition->setClass(FakeSubService::class);

        $definition->setFactory(
            fn (IocContainer $ioc) : FakeOptionalArgService
                => new FakeOptionalArgService('factory'),
        );

        $service = $definition->buildInstance($this->ioc);

        $this->assertInstanceOf(FakeOptionalArgService::class, $service);
        $this->assertSame('factory', $service->name);
    }

    public function testBuildWithFactoryReturningNonObject() : void
    {
        $definition = new Definition(FakeService::class);

        $definition->setFactory(
            /** @phpstan-ignore argument.type (intentionally returns a non-object) */
            fn (IocContainer $ioc) : string => 'not an object',
        );

        $this->expectException(ServiceThrowable::class);
        $definition->buildInstance($this->ioc);
    }

    public function testBuildWithFactoryReturningNull() : void
    {
        $definition = new Definition(FakeService::class);

        $definition->setFactory(
            /** @phpstan-ignore argument.type (intentionally returns null) */
            fn (IocContainer $ioc) : ?object => null,
        );

        $this->expectException(ServiceThrowable::class);
        $definition->buildInstance($this->ioc);
    }

    public function testBuildWithFactoryExceptionPropagates() : void
    {
        $definition = new Definition(FakeService::class);

        $definition->setFactory(
            fn (IocContainer $ioc) : object
                => throw new RuntimeException('factory failed'),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('factory failed');
        $definition->buildInstance($this->ioc);
    }

    public function testBuildWithClassPrecedesServiceName() : void
    {
        $definition = new Definition(FakeService::class);
        $definition->setClass(FakeSubService::class);

        $this->assertInstanceOf(
            FakeSubService::class,
            $definition->buildInstance($this->ioc),
        );
    }

    public function testBuildWithServiceNameAsClass() : void
    {
        $definition = new Definition(FakeService::class);
        $service = $definition->buildInstance($this->ioc);
        $this->assertSame(FakeService::class, $service::class);
    }

    public function testBuildWithOptionalConstructorArguments() : void
    {
        $definition = new Definition(FakeOptionalArgService::class);
        $service = $definition->buildInstance($this->ioc);
        $this->assertInstanceOf(FakeOptionalArgService::class, $service);
        $this->assertSame('default', $service->name);
    }

    public function testBuildWithRequiredConstructorArguments() : void
    {
        $definition = new Definition(FakeDecorator::class);
        $this->expectException(ServiceThrowable::class);
        $definition->buildInstance($this->ioc);
    }

    public function testBuildWithAbstractClass() : void
    {
        $definition = new Definition(FakeAbstractService::class);
        $this->expectException(ServiceThrowable::class);
        $definition->buildInstance($this->ioc);
    }

    public function testBuildWithInterface() : void
    {
        $definition = new Definition(ServiceThrowable::class);
        $this->expectException(ServiceThrowable::class);
        $definition->buildInstance($this->ioc);
    }

    public function testBuildWithServiceNameNotAClass() : void
    {
        $definition = new Definition('db.replica');
        $this->expectException(ServiceThrowable::class);
        $definition->buildInstance($this->ioc);
    }

    public function testBuildWithClassNotAClass() : void
    {
        $definition = new Definition(FakeService::class);

        /** @phpstan-ignore argument.type (intentionally not a class) */
        $definition->setClass('NoSuchClass');

        $this->expectException(ServiceThrowable::class);
        $definition->buildInstance($this->ioc);
    }

    public function testBuildReturnsNewInstanceEachTime() : void
    {
        $definition = new Definition(FakeService::class);

        $this->assertNotSame(
            $definition->buildInstance($this->ioc),
            $definition->buildInstance($this->ioc),
        );
    }

    public function testBuildPassesContainerThenServiceToEachExtender() : void
    {
        $received = [];
        $definition = new Definition(FakeService::class);

        $definition->addExtender(
            function (mixed ...$args) use (&$received) : void {
                $received[] = $args;
            },
        );

        $service = $definition->buildInstance($this->ioc);

        $this->assertSame([[$this->ioc, $service]], $received);
    }

    public function testBuildAppliesExtendersInOrder() : void
    {
        $definition = new Definition(FakeService::class);

        $definition->setExtenders([
            function (IocContainer $ioc, FakeService $service) : void {
                $service->note .= 'a';
            },
            function (IocContainer $ioc, FakeService $service) : void {
                $service->note .= 'b';
            },
        ]);

        $definition->addExtender(
            function (IocContainer $ioc, FakeService $service) : void {
                $service->note .= 'c';
            },
        );

        $service = $definition->buildInstance($this->ioc);

        $this->assertInstanceOf(FakeService::class, $service);
        $this->assertSame('abc', $service->note);
    }

    public function testBuildExtenderReturningNullKeepsService() : void
    {
        $definition = new Definition(FakeService::class);

        $definition->addExtender(
            fn (IocContainer $ioc, FakeService $service) : null => null,
        );

        $this->assertInstanceOf(
            FakeService::class,
            $definition->buildInstance($this->ioc),
        );
    }

    public function testBuildExtenderReturningObjectReplacesService() : void
    {
        $passedOn = null;
        $definition = new Definition(FakeService::class);

        $definition->addExtender(
            fn (IocContainer $ioc, FakeService $service) : FakeDecorator
                => new FakeDecorator($service),
        );

        $definition->addExtender(
            function (IocContainer $ioc, object $service) use (&$passedOn) : void {
                $passedOn = $service;
            },
        );

        $service = $definition->buildInstance($this->ioc);

        $this->assertInstanceOf(FakeDecorator::class, $service);
        $this->assertInstanceOf(FakeService::class, $service->inner);
        $this->assertSame($service, $passedOn);
    }

    public function testBuildExtenderReturningNonObject() : void
    {
        $definition = new Definition(FakeService::class);

        $definition->addExtender(
            fn (IocContainer $ioc, FakeService $service) : string
                => 'not an object',
        );

        $this->expectException(ServiceThrowable::class);
        $definition->buildInstance($this->ioc);
    }
}
