<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use Fiber;
use IocInterop\Interface\IocContainer;
use IocInterop\Interface\IocThrowable;
use ReflectionProperty;
use RuntimeException;
use ServiceInterop\Impl\Fake\FakeAbstractService;
use ServiceInterop\Impl\Fake\FakeCloningService;
use ServiceInterop\Impl\Fake\FakeDecorator;
use ServiceInterop\Impl\Fake\FakeHeldFailureService;
use ServiceInterop\Impl\Fake\FakeMissingDependency;
use ServiceInterop\Impl\Fake\FakeSerializingService;
use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Impl\Fake\FakeSubService;
use ServiceInterop\Interface\ServiceDefinition;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceThrowable;
use Throwable;

class ContainerTest extends \PHPUnit\Framework\TestCase
{
    protected Services $services;

    protected Container $container;

    protected function setUp() : void
    {
        $this->services = new Services();
        $this->container = new Container($this->services);
    }

    public function testGetServiceReturnsSetInstance() : void
    {
        $service = new FakeService();
        $this->services->setInstance('foo', $service, ServiceLifetime::SINGLETON);
        $this->assertSame($service, $this->container->getService('foo'));
    }

    public function testGetServiceFollowsAliases() : void
    {
        $service = new FakeService();

        $this->services
            ->setInstance(FakeService::class, $service, ServiceLifetime::SCOPED);

        $this->services->setAlias('bar', FakeService::class);
        $this->services->setAlias('foo', 'bar');
        $this->assertSame($service, $this->container->getService('foo'));
    }

    public function testGetServicePassesTheContainerToTheFactory() : void
    {
        $received = null;

        $this->services->definition('foo')->setFactory(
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
        $this->services
            ->definition('foo')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService());

        $first = $this->container->getService('foo');
        $this->assertSame($first, $this->container->getService('foo'));

        $this->services->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertNotSame($first, $this->container->getService('foo'));
    }

    public function testGetServiceSharesSingleton() : void
    {
        $this->services
            ->definition('foo')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService())
            ->setLifetime(ServiceLifetime::SINGLETON);

        $first = $this->container->getService('foo');
        $this->services->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertSame($first, $this->container->getService('foo'));
    }

    public function testGetServiceDoesNotShareTransient() : void
    {
        $this->services
            ->definition('foo')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService())
            ->setLifetime(ServiceLifetime::TRANSIENT);

        $first = $this->container->getService('foo');
        $this->assertNotSame($first, $this->container->getService('foo'));
        $this->assertFalse($this->services->hasInstance('foo'));
    }

    public function testGetServiceSharesUnderTheFinalServiceName() : void
    {
        $this->services->setAlias('foo', FakeService::class);
        $service = $this->container->getService('foo');

        $this->assertSame(
            $service,
            $this->container->getService(FakeService::class),
        );

        $this->services->unsetAlias('foo');
        $this->assertTrue($this->services->hasInstance(FakeService::class));
        $this->assertFalse($this->services->hasInstance('foo'));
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
        $this->assertFalse($this->services->hasDefinition('db.replica'));
    }

    public function testGetServiceWrapsFactoryFailure() : void
    {
        $failure = new RuntimeException('factory failed');

        $this->services
            ->definition('foo')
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
        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) : FakeService {
                $service = new FakeService();

                $this->services
                    ->setInstance('foo', $service, ServiceLifetime::SINGLETON);

                return $service;
            },
        );

        $this->expectException(IocThrowable::class);
        $this->container->getService('foo');
    }

    public function testGetServiceKeepsInstanceSetUnderAnotherLifetime() : void
    {
        $placeholder = new FakeService();

        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) use ($placeholder) : FakeService {
                $this->services
                    ->setInstance('foo', $placeholder, ServiceLifetime::SINGLETON);

                return new FakeService();
            },
        );

        try {
            $this->container->getService('foo');
            $this->fail('Expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertInstanceOf(ServiceThrowable::class, $e->getPrevious());
        }

        // the instance stays set, and later calls return it
        $this->assertSame($placeholder, $this->services->getInstance('foo'));
        $this->assertSame($placeholder, $this->container->getService('foo'));
    }

    public function testGetServiceReturnsInstanceSetUnderTheDefinitionLifetime() : void
    {
        $placeholder = new FakeService();

        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) use ($placeholder) : FakeService {
                $this->services
                    ->setInstance('foo', $placeholder, ServiceLifetime::SCOPED);

                return new FakeService();
            },
        );

        $this->assertSame($placeholder, $this->container->getService('foo'));
    }

    public function testGetServicePassesIocThrowableThrough() : void
    {
        $this->services
            ->definition('foo')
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

    public function testGetServicePassesThroughIocThrowableFromConstructor() : void
    {
        $failure = new FakeMissingDependency('created before the build');
        FakeHeldFailureService::$failure = $failure;

        try {
            $this->container->getService(FakeHeldFailureService::class);
            $this->fail('Expected the IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testGetServiceDetectsCircularDependencyThroughAnAliasAtTheFirstRepeat() : void
    {
        $calls = 0;
        $this->services->setAlias('foo', 'bar');

        $this->services->definition('bar')->setFactory(
            function (IocContainer $ioc) use (&$calls) : object {
                $calls ++;
                return $ioc->getService('bar');
            },
        );

        try {
            $this->container->getService('foo');
            $this->fail('Expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertStringContainsString('bar -> bar', $e->getMessage());
            $this->assertSame(1, $calls);
        }
    }

    public function testGetServiceThrowsWhenItsNameBecomesAnAliasDuringTheBuild() : void
    {
        $held = new FakeService();
        $services = $this->services;
        $services->setInstance('baz', $held, ServiceLifetime::SINGLETON);
        $services->setAlias('foo', 'bar');

        $services->definition('bar')
            ->setLifetime(ServiceLifetime::SINGLETON)
            ->setFactory(
                function (IocContainer $ioc) use ($services) : object {
                    $services->unsetDefinition('bar');
                    $services->setAlias('bar', 'baz');
                    return new FakeService();
                },
            );

        try {
            $this->container->getService('foo');
            $this->fail('Expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertStringContainsString(
                "'bar' became an alias while it was being built",
                $e->getMessage(),
            );

            $this->assertSame($held, $services->getInstance('baz'));
        }
    }

    public function testGetServiceReturnsATransientWhoseNameBecomesAnAliasDuringTheBuild() : void
    {
        $services = $this->services;

        $services->setInstance(
            'baz',
            new FakeService(),
            ServiceLifetime::SINGLETON,
        );

        $built = new FakeService();

        $services->definition('bar')
            ->setLifetime(ServiceLifetime::TRANSIENT)
            ->setFactory(
                function (IocContainer $ioc) use ($services, $built) : object {
                    $services->unsetDefinition('bar');
                    $services->setAlias('bar', 'baz');
                    return $built;
                },
            );

        $this->assertSame($built, $this->container->getService('bar'));
    }

    public function testGetServiceDetectsCircularDependency() : void
    {
        $this->services
            ->definition('foo')
            ->setFactory(
                fn (IocContainer $ioc) : object => $ioc->getService('bar'),
            );

        $this->services
            ->definition('bar')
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
        $this->services
            ->definition('bar')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService());

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('foo'),
        );
    }

    public function testGetServiceBuildsOneTransientServiceInTwoFibers() : void
    {
        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) : FakeService {
                Fiber::suspend();
                return new FakeService();
            },
        )->setLifetime(ServiceLifetime::TRANSIENT);

        $one = new Fiber(fn () => $this->container->getService('foo'));
        $two = new Fiber(fn () => $this->container->getService('foo'));

        // the second fiber builds the service while the first is suspended in it
        $one->start();
        $two->start();
        $one->resume();
        $two->resume();

        $this->assertInstanceOf(FakeService::class, $one->getReturn());
        $this->assertInstanceOf(FakeService::class, $two->getReturn());
        $this->assertNotSame($one->getReturn(), $two->getReturn());
    }

    public function testGetServiceKeepsAnInstanceSetDuringItsBuild() : void
    {
        $placeholder = new FakeService();
        $during = null;

        $this->services
            ->definition('foo')
            ->setFactory(
                function (
                    IocContainer $ioc,
                ) use ($placeholder, &$during) : FakeService {
                    $this->services
                        ->setInstance('foo', $placeholder, ServiceLifetime::SCOPED);

                    $during = $ioc->getService('foo');
                    return new FakeService();
                },
            );

        $this->assertSame($placeholder, $this->container->getService('foo'));
        $this->assertSame($placeholder, $during);
        $this->assertSame($placeholder, $this->services->getInstance('foo'));
    }

    public function testGetServiceKeepsOneSharedInstanceAcrossFibers() : void
    {
        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) : FakeService {
                Fiber::suspend();
                return new FakeService();
            },
        );

        $one = new Fiber(fn () => $this->container->getService('foo'));
        $two = new Fiber(fn () => $this->container->getService('foo'));

        $one->start();
        $two->start();
        $one->resume();
        $two->resume();

        $this->assertSame($one->getReturn(), $two->getReturn());
        $this->assertSame($one->getReturn(), $this->container->getService('foo'));
    }

    public function testGetServiceInAFiberStartedBeneathABuildOutsideAnyFiber() : void
    {
        $task = new Fiber(fn () => $this->container->getService('foo'));

        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) use ($task) : FakeService {
                if (Fiber::getCurrent() !== null) {
                    Fiber::suspend();
                    return new FakeService();
                }

                // an event loop waits outside any fiber by running its tasks from a fiber of its own
                $loop = new Fiber(
                    function () use ($task) : void {
                        $task->start();
                        $task->resume();
                    },
                );

                $loop->start();
                return new FakeService();
            },
        );

        $service = $this->container->getService('foo');

        $this->assertInstanceOf(FakeService::class, $task->getReturn());
        $this->assertSame($task->getReturn(), $service);
    }

    public function testGetServiceBuildsOneServiceTwiceInOneFiber() : void
    {
        $this->services
            ->definition('foo')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService())
            ->setLifetime(ServiceLifetime::TRANSIENT);

        $built = [];

        $fiber = new Fiber(
            function () use (&$built) : void {
                $built[] = $this->container->getService('foo');
                $built[] = $this->container->getService('foo');
            },
        );

        $fiber->start();
        $this->assertCount(2, $built);
    }

    public function testGetServiceDetectsCircularDependencyThroughANestedFiber() : void
    {
        $this->setNestedFiberCycle();

        try {
            $this->container->getService('foo');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                'Circular service dependency: foo -> foo',
                $e->getMessage(),
            );
        }
    }

    public function testGetServiceDetectsCircularDependencyThroughAFiberNestedInAFiber() : void
    {
        $this->setNestedFiberCycle();
        $fiber = new Fiber(fn () => $this->container->getService('foo'));

        try {
            $fiber->start();
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                'Circular service dependency: foo -> foo',
                $e->getMessage(),
            );
        }
    }

    /**
     * Sets a factory for 'foo' that asks for 'foo' from a new fiber; past a
     * few levels it returns a service, so an undetected cycle ends.
     */
    protected function setNestedFiberCycle() : void
    {
        $depth = 0;

        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) use (&$depth) : object {
                if (++ $depth > 3) {
                    return new FakeService();
                }

                $fiber = new Fiber(fn () => $ioc->getService('foo'));
                $fiber->start();
                return new FakeService();
            },
        )->setLifetime(ServiceLifetime::TRANSIENT);
    }

    public function testGetServiceNamesCircularPathInCallStackOrderAcrossFibers() : void
    {
        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) : object {
                Fiber::suspend();
                return $ioc->getService('bar');
            },
        );

        $other = new Fiber(fn () => $this->container->getService('foo'));

        // this build resumes the fiber suspended in 'foo', which then asks for 'bar'
        $this->services->definition('bar')->setFactory(
            function (IocContainer $ioc) use ($other) : object {
                $other->resume();
                return new FakeService();
            },
        );

        $other->start();
        $fiber = new Fiber(fn () => $this->container->getService('bar'));

        try {
            $fiber->start();
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                'Circular service dependency: bar -> foo -> bar',
                $e->getMessage(),
            );
        }
    }

    public function testGetServiceNamesCircularPathInCallStackOrderAcrossThreeFibers() : void
    {
        $p = new Fiber(fn () => $this->container->getService('p'));
        $o = new Fiber(fn () => $this->container->getService('o'));

        $this->services->definition('p')->setFactory(
            function (IocContainer $ioc) : object {
                Fiber::suspend();
                return $ioc->getService('x');
            },
        );

        $this->services->definition('o')->setFactory(
            function (IocContainer $ioc) use ($p) : object {
                Fiber::suspend();
                $p->resume();
                return new FakeService();
            },
        );

        $this->services->definition('x')->setFactory(
            function (IocContainer $ioc) use ($o) : object {
                $o->resume();
                return new FakeService();
            },
        );

        // p's record is made before o's, the reverse of their order on the call stack
        $p->start();
        $o->start();
        $fiber = new Fiber(fn () => $this->container->getService('x'));

        try {
            $fiber->start();
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                'Circular service dependency: x -> o -> p -> x',
                $e->getMessage(),
            );
        }
    }

    public function testGetServiceDetectsCircularDependencyInFiber() : void
    {
        $this->services
            ->definition('foo')
            ->setFactory(
                fn (IocContainer $ioc) : object => $ioc->getService('bar'),
            );

        $this->services->definition('bar')->setFactory(
            function (IocContainer $ioc) : object {
                Fiber::suspend();
                return $ioc->getService('foo');
            },
        );

        $fiber = new Fiber(fn () => $this->container->getService('foo'));
        $fiber->start();

        try {
            $fiber->resume();
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertStringContainsString(
                'foo -> bar -> foo',
                $e->getMessage(),
            );
        }
    }

    public function testGetServiceInAFiberLeavesNoRecordBehind() : void
    {
        $container = new class ($this->services) extends Container {
            /**
             * @return array<array-key, mixed>
             */
            public function getResolving() : array
            {
                return $this->resolving;
            }

            /**
             * @return array<array-key, mixed>
             */
            public function getFibers() : array
            {
                return $this->fibers;
            }
        };

        $this->services
            ->definition('foo')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService());

        $fiber = new Fiber(fn () => $container->getService('foo'));
        $fiber->start();

        $this->assertSame([], $container->getResolving());
        $this->assertSame([], $container->getFibers());
    }

    public function testGetServiceFromACloneInsideAFiber() : void
    {
        $this->services->definition('warm')->setClass(FakeService::class);
        $this->container->getService('warm');
        $clone = clone $this->container;

        $this->services
            ->definition('foo')
            ->setFactory(
                fn (IocContainer $ioc) : object
                    => $ioc === $clone
                        ? new FakeService()
                        : $clone->getService('foo'),
            )
            ->setLifetime(ServiceLifetime::TRANSIENT);

        $fiber = new Fiber(fn () => $this->container->getService('foo'));
        $fiber->start();

        $this->assertInstanceOf(FakeService::class, $fiber->getReturn());
    }

    public function testGetServiceFromACloneTakenDuringABuildInsideAFiber() : void
    {
        $kept = [];

        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) use (&$kept) : FakeService {
                $kept[] = clone $ioc;
                return new FakeService();
            },
        )->setLifetime(ServiceLifetime::TRANSIENT);

        $fiber = new Fiber(
            function () use (&$kept) : object {
                $this->container->getService('foo');
                return $kept[0]->getService('foo');
            },
        );

        $fiber->start();
        $this->assertInstanceOf(FakeService::class, $fiber->getReturn());
    }

    public function testCloneTakenDuringABuildOutsideAFiberStartsWithNoRecord() : void
    {
        $kept = [];

        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) use (&$kept) : FakeService {
                $kept[] = clone $ioc;
                return new FakeService();
            },
        )->setLifetime(ServiceLifetime::TRANSIENT);

        $this->container->getService('foo');

        $this->assertSame(
            [],
            (new ReflectionProperty($kept[0], 'resolving'))->getValue($kept[0]),
        );
    }

    public function testUnserializedCopyStartsWithNoRecord() : void
    {
        $this->services
            ->definition(FakeSerializingService::class)
            ->setLifetime(ServiceLifetime::TRANSIENT);

        FakeSerializingService::$container = $this->container;
        FakeSerializingService::$serialized = null;
        $this->container->getService(FakeSerializingService::class);

        // serialized during its build, outside any fiber
        $copy = unserialize((string) FakeSerializingService::$serialized);
        $this->assertInstanceOf(Container::class, $copy);

        $this->assertSame(
            [],
            (new ReflectionProperty($copy, 'resolving'))->getValue($copy),
        );
    }

    public function testCloneTakenDuringABuildInsideAFiberSerializes() : void
    {
        $this->services
            ->definition(FakeCloningService::class)
            ->setLifetime(ServiceLifetime::TRANSIENT);

        FakeCloningService::$container = $this->container;
        FakeCloningService::$clone = null;

        $fiber = new Fiber(
            fn () => $this->container->getService(FakeCloningService::class),
        );

        $fiber->start();
        $clone = FakeCloningService::$clone;
        FakeCloningService::$clone = null;

        $this->assertInstanceOf(Container::class, $clone);

        $this->assertSame(
            [],
            (new ReflectionProperty($clone, 'fibers'))->getValue($clone),
        );

        $this->assertInstanceOf(Container::class, unserialize(serialize($clone)));
    }

    public function testGetServiceNumericName() : void
    {
        $this->services
            ->definition('123')
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService());

        $this->services->setAlias('456', '123');

        $service = $this->container->getService('456');
        $this->assertSame($service, $this->container->getService('123'));
        $this->assertTrue($this->container->hasService('456'));
    }

    public function testHasServiceForInstance() : void
    {
        $this->services
            ->setInstance('foo', new FakeService(), ServiceLifetime::SCOPED);

        $this->services->setAlias('bar', 'foo');
        $this->assertTrue($this->container->hasService('foo'));
        $this->assertTrue($this->container->hasService('bar'));
    }

    public function testHasServiceForFactoryDoesNotBuild() : void
    {
        $calls = 0;

        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) use (&$calls) : FakeService {
                $calls ++;
                return new FakeService();
            },
        );

        $this->assertTrue($this->container->hasService('foo'));
        $this->assertSame(0, $calls);
        $this->assertFalse($this->services->hasInstance('foo'));
    }

    public function testHasServiceForClasses() : void
    {
        // instantiable classes, defined or not
        $this->assertTrue($this->container->hasService(FakeService::class));
        $this->services->definition('foo')->setClass(FakeSubService::class);
        $this->assertTrue($this->container->hasService('foo'));

        // a constructor with required arguments might be autowired by a subclass
        $this->assertTrue($this->container->hasService(FakeDecorator::class));

        // building these fails under any conforming definition
        $this->assertFalse(
            $this->container->hasService(FakeAbstractService::class),
        );

        $this->assertFalse($this->container->hasService(ServiceThrowable::class));
        $this->assertFalse($this->container->hasService(ServiceLifetime::class));
        $this->services->definition('bar');
        $this->assertFalse($this->container->hasService('bar'));
    }

    public function testHasServiceForALabelWithAClass() : void
    {
        $this->services->definition('bar.label')->setClass(FakeService::class);
        $this->services->setAlias('log', 'bar.label');
        $this->assertTrue($this->container->hasService('bar.label'));
        $this->assertTrue($this->container->hasService('log'));

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('bar.label'),
        );

        $this->services
            ->definition('baz.label')
            ->setClass(FakeAbstractService::class);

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

        $this->services->setDefinition($definition);
        $this->assertTrue($this->container->hasService(FakeService::class));

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService(FakeService::class),
        );
    }

    public function testHasServiceAgreesWithOverriddenClass() : void
    {
        $definition = new class ('svc') extends Definition {
            public function hasClass() : bool
            {
                return true;
            }

            public function getClass() : string
            {
                return FakeAbstractService::class;
            }
        };

        $definition->setClass(FakeService::class);
        $this->services->setDefinition($definition);
        $this->assertFalse($this->container->hasService('svc'));
        $this->expectException(IocThrowable::class);
        $this->container->getService('svc');
    }

    public function testHasServiceAgreesWithOverriddenHasFactory() : void
    {
        $definition = new class ('label') extends Definition {
            public function hasFactory() : bool
            {
                return false;
            }
        };

        $definition->setFactory(
            fn (IocContainer $ioc) : FakeService => new FakeService(),
        );

        $this->services->setDefinition($definition);
        $this->assertFalse($this->container->hasService('label'));
        $this->expectException(IocThrowable::class);
        $this->container->getService('label');
    }

    public function testHasServiceUnknownLeavesNoDefinition() : void
    {
        $this->assertFalse($this->container->hasService('db.replica'));
        $this->assertFalse($this->services->hasDefinition('db.replica'));

        $this->services->setAlias('foo', 'db.replica');
        $this->assertFalse($this->container->hasService('foo'));
    }

    public function testHasServiceUsesTheDefinitionNewDefinitionReturns() : void
    {
        $services = new class extends Services {
            public function newDefinition(string $serviceName) : ServiceDefinition
            {
                $definition = new Definition($serviceName);

                return str_starts_with($serviceName, 'plain.')
                    ? $definition->setClass(FakeService::class)
                    : $definition;
            }
        };

        $container = new Container($services);
        $this->assertTrue($container->hasService('plain.one'));

        $this->assertInstanceOf(
            FakeService::class,
            $container->getService('plain.one'),
        );

        $this->assertFalse($container->hasService('other.one'));
    }

    public function testHasServiceUsesTheNameOfTheDefinitionItBuilds() : void
    {
        // a registry whose newDefinition() names the definition for another service
        $services = new class extends Services {
            public function newDefinition(string $serviceName) : ServiceDefinition
            {
                return new Definition(FakeService::class);
            }
        };

        $container = new Container($services);
        $this->assertTrue($container->hasService('misnamed'));

        $this->assertInstanceOf(
            FakeService::class,
            $container->getService('misnamed'),
        );
    }

    public function testHasServiceFollowsAnAliasWhenNewDefinitionDoesNot() : void
    {
        $services = new class extends Services {
            public function newDefinition(string $serviceName) : ServiceDefinition
            {
                $definition = new Definition($serviceName);

                return str_starts_with($serviceName, 'plain.')
                    ? $definition->setClass(FakeService::class)
                    : $definition;
            }
        };

        $services->setAlias('x', 'plain.one');
        $container = new Container($services);
        $this->assertTrue($container->hasService('x'));
        $this->assertInstanceOf(FakeService::class, $container->getService('x'));
    }

    public function testHasServiceUsesAFactoryNewDefinitionReturns() : void
    {
        $services = new class extends Services {
            public function newDefinition(string $serviceName) : ServiceDefinition
            {
                return (new Definition($serviceName))
                    ->setFactory(
                        fn (IocContainer $ioc) : FakeService => new FakeService(),
                    );
            }
        };

        $container = new Container($services);
        $this->assertTrue($container->hasService('db.replica'));
        $this->assertFalse($services->hasDefinition('db.replica'));

        $this->assertInstanceOf(
            FakeService::class,
            $container->getService('db.replica'),
        );
    }

    public function testHasServiceIsFalseWhenNewDefinitionRefusesTheName() : void
    {
        $services = new class extends Services {
            public function newDefinition(string $serviceName) : ServiceDefinition
            {
                throw new ServiceException("unknown service '{$serviceName}'");
            }
        };

        $container = new Container($services);
        $this->assertFalse($container->hasService(FakeService::class));
        $this->expectException(IocThrowable::class);
        $container->getService(FakeService::class);
    }

    public function testHasServiceLetsOtherNewDefinitionFailuresThrough() : void
    {
        $failure = new RuntimeException('registry failed');

        $services = new class ($failure) extends Services {
            public function __construct(protected RuntimeException $failure)
            {
            }

            public function newDefinition(string $serviceName) : ServiceDefinition
            {
                throw $this->failure;
            }
        };

        $container = new Container($services);

        try {
            $container->hasService(FakeService::class);
            $this->fail('expected the RuntimeException');
        } catch (Throwable $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testGetServiceWrapsAnError() : void
    {
        $error = new \Error('factory failed');

        $this->services->definition('foo')->setFactory(
            function (IocContainer $ioc) use ($error) : FakeService {
                throw $error;
            },
        );

        try {
            $this->container->getService('foo');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame($error, $e->getPrevious());
        }
    }

    public function testGetServiceWrapsAnErrorFromAConstructor() : void
    {
        try {
            $this->container->getService(\WeakReference::class);
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertInstanceOf(\Error::class, $e->getPrevious());
        }
    }
}
