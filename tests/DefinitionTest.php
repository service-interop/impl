<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use Error;
use Fiber;
use Generator;
use IocInterop\Interface\IocContainer;
use LogicException;
use ParseError;
use ReflectionClass;
use ReflectionException;
use RuntimeException;
use ServiceInterop\Impl\Fake\FakeAbstractConstructorService;
use ServiceInterop\Impl\Fake\FakeAbstractService;
use ServiceInterop\Impl\Fake\FakeAutoloadingDefaultConstructorService;
use ServiceInterop\Impl\Fake\FakeAutoloadingDefaultService;
use ServiceInterop\Impl\Fake\FakeBadClassConstantConstructorService;
use ServiceInterop\Impl\Fake\FakeBadClassConstantService;
use ServiceInterop\Impl\Fake\FakeBadDefaultConstructorService;
use ServiceInterop\Impl\Fake\FakeBadDefaultService;
use ServiceInterop\Impl\Fake\FakeContainer;
use ServiceInterop\Impl\Fake\FakeDecorator;
use ServiceInterop\Impl\Fake\FakeEnumService;
use ServiceInterop\Impl\Fake\FakeHeldFailureService;
use ServiceInterop\Impl\Fake\FakeInstancer;
use ServiceInterop\Impl\Fake\FakeNestedFactoryService;
use ServiceInterop\Impl\Fake\FakeNestedRefusalService;
use ServiceInterop\Impl\Fake\FakeOdbcConstructorService;
use ServiceInterop\Impl\Fake\FakeOptionalArgService;
use ServiceInterop\Impl\Fake\FakePrivateConstructorService;
use ServiceInterop\Impl\Fake\FakeProtectedConstructorService;
use ServiceInterop\Impl\Fake\FakeRethrownRefusalService;
use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Impl\Fake\FakeSubService;
use ServiceInterop\Impl\Fake\FakeSuspendingService;
use ServiceInterop\Impl\Fake\FakeThrowingService;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceThrowable;
use Throwable;
use TypeError;
use WeakReference;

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

    public function testServiceNameDoesNotChange() : void
    {
        $definition = new Definition('db.replica');

        $definition->setClass(FakeService::class)
            ->setFactory(fn (IocContainer $ioc) : FakeService => new FakeService())
            ->addExtender(fn (IocContainer $ioc, object $service) : null => null)
            ->setLifetime(ServiceLifetime::SINGLETON);

        $this->assertSame('db.replica', $definition->getServiceName());
        $definition->buildInstance($this->ioc);
        $definition->unsetClass()->unsetFactory()->unsetExtenders();
        $this->assertSame('db.replica', $definition->getServiceName());
    }

    public function testServiceNameSurvivesAnotherConstruct() : void
    {
        $definition = new Definition('db.replica');

        try {
            $definition->__construct('db.primary');
            $this->fail('expected an Error');
        } catch (Error) {
            $this->assertSame('db.replica', $definition->getServiceName());
        }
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

    public function testBuildUsesTheClassGetClassReturns() : void
    {
        $definition = new class (FakeService::class) extends Definition {
            public function hasClass() : bool
            {
                return true;
            }

            public function getClass() : string
            {
                return FakeSubService::class;
            }
        };

        $this->assertInstanceOf(
            FakeSubService::class,
            $definition->buildInstance($this->ioc),
        );
    }

    public function testBuildIgnoresAClassHasClassDenies() : void
    {
        $definition = new class (FakeService::class) extends Definition {
            public function hasClass() : bool
            {
                return false;
            }
        };

        $definition->setClass(FakeSubService::class);
        $service = $definition->buildInstance($this->ioc);
        $this->assertSame(FakeService::class, $service::class);
    }

    public function testBuildUsesTheFactoryGetFactoryReturns() : void
    {
        $definition = new class (FakeService::class) extends Definition {
            public function getFactory() : callable
            {
                return fn (IocContainer $ioc) : FakeSubService
                    => new FakeSubService();
            }
        };

        $definition->setFactory(
            fn (IocContainer $ioc) : FakeService => new FakeService(),
        );

        $this->assertInstanceOf(
            FakeSubService::class,
            $definition->buildInstance($this->ioc),
        );
    }

    public function testBuildIgnoresAFactoryHasFactoryDenies() : void
    {
        $definition = new class (FakeService::class) extends Definition {
            public function hasFactory() : bool
            {
                return false;
            }
        };

        $definition->setFactory(
            fn (IocContainer $ioc) : FakeSubService => new FakeSubService(),
        );

        $service = $definition->buildInstance($this->ioc);
        $this->assertSame(FakeService::class, $service::class);
    }

    public function testBuildAppliesExtendersInTheOrderGetExtendersReturns() : void
    {
        $definition = new class (FakeService::class) extends Definition {
            public function getExtenders() : array
            {
                return array_reverse($this->extenders);
            }
        };

        $definition->setExtenders([
            function (IocContainer $ioc, FakeService $service) : void {
                $service->note .= 'a';
            },
            function (IocContainer $ioc, FakeService $service) : void {
                $service->note .= 'b';
            },
        ]);

        $service = $definition->buildInstance($this->ioc);
        $this->assertInstanceOf(FakeService::class, $service);
        $this->assertSame('ba', $service->note);
    }

    public function testBuildWithClassTheEngineRefusesPropagates() : void
    {
        $definition = new Definition(Generator::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the Error');
        } catch (Throwable $e) {
            $this->assertSame(\Error::class, $e::class);
            $this->assertStringContainsString('Generator', $e->getMessage());
        }
    }

    public function testBuildWithFailingPropertyDefaultPropagates() : void
    {
        $definition = new Definition(FakeBadDefaultService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the Error');
        } catch (Throwable $e) {
            $this->assertSame(\Error::class, $e::class);
            $this->assertStringContainsString('NO_SUCH_CONSTANT', $e->getMessage());
        }
    }

    public function testBuildWithFailingClassConstantDefaultPropagates() : void
    {
        $definition = new Definition(FakeBadClassConstantService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the Error');
        } catch (Throwable $e) {
            $this->assertSame(\Error::class, $e::class);
            $this->assertStringContainsString('NO_SUCH_CONSTANT', $e->getMessage());
        }
    }

    public function testBuildWithConstructorAndFailingPropertyDefaultPropagates() : void
    {
        $definition = new Definition(FakeBadDefaultConstructorService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the Error');
        } catch (Throwable $e) {
            $this->assertSame(\Error::class, $e::class);
            $this->assertStringContainsString('NO_SUCH_CONSTANT', $e->getMessage());
        }
    }

    public function testBuildWithConstructorAndFailingClassConstantDefaultPropagates() : void
    {
        $definition = new Definition(FakeBadClassConstantConstructorService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the Error');
        } catch (Throwable $e) {
            $this->assertSame(\Error::class, $e::class);
            $this->assertStringContainsString('NO_SUCH_CONSTANT', $e->getMessage());
        }
    }

    public function testBuildWithSubclassOfClassTheEngineRefusesPropagates() : void
    {
        if (! class_exists(\Odbc\Connection::class)) {
            $this->markTestSkipped('The odbc extension is not loaded.');
        }

        $definition = new Definition(FakeOdbcConstructorService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the Error');
        } catch (Throwable $e) {
            $this->assertSame(\Error::class, $e::class);
            $this->assertStringContainsString('Odbc\\Connection', $e->getMessage());
        }
    }

    public function testBuildWithConstructorThatIsRefusedInsideItPropagates() : void
    {
        $definition = new Definition(FakeNestedRefusalService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the Error');
        } catch (Throwable $e) {
            $this->assertSame(\Error::class, $e::class);
        }
    }

    public function testBuildWithConstructorWhoseFactoryIsRefusedPropagates() : void
    {
        $definition = new Definition(FakeNestedFactoryService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the ReflectionException');
        } catch (Throwable $e) {
            $this->assertSame(ReflectionException::class, $e::class);
        }
    }

    public function testBuildWithPrivateConstructor() : void
    {
        $definition = new Definition(FakePrivateConstructorService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            $this->assertStringContainsString(
                'is not instantiable',
                $e->getMessage(),
            );

            $this->assertNull($e->getPrevious());
        }
    }

    public function testBuildWithProtectedConstructor() : void
    {
        $definition = new Definition(FakeProtectedConstructorService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            $this->assertStringContainsString(
                'is not instantiable',
                $e->getMessage(),
            );

            $this->assertNull($e->getPrevious());
        }
    }

    public function testBuildWithEnum() : void
    {
        $definition = new Definition(FakeEnumService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            $this->assertStringContainsString(
                'is not instantiable',
                $e->getMessage(),
            );

            $this->assertNull($e->getPrevious());
        }
    }

    public function testBuildWithConstructorThatThrowsPropagates() : void
    {
        $definition = new Definition(WeakReference::class);
        $this->expectException(\Error::class);
        $definition->buildInstance($this->ioc);
    }

    public function testBuildWithUserlandConstructorThatThrowsPropagates() : void
    {
        $definition = new Definition(FakeThrowingService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the constructor exception');
        } catch (Throwable $e) {
            $this->assertSame(RuntimeException::class, $e::class);
            $this->assertSame('constructor failed', $e->getMessage());
        }
    }

    public function testBuildWithConstructorThatThrowsOneCreatedEarlierPropagates() : void
    {
        $failure = new LogicException('created before the build');
        FakeHeldFailureService::$failure = $failure;
        $definition = new Definition(FakeHeldFailureService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the constructor exception');
        } catch (Throwable $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testBuildWithConstructorThatThrowsOneCreatedAtAnyDepthPropagates() : void
    {
        $this->assertPropagatesWhenCreatedAtAnyDepth(
            fn () : Throwable => new LogicException('deep'),
        );
    }

    public function testBuildWithConstructorThatThrowsAnotherReflectionRefusalPropagates() : void
    {
        $this->assertPropagatesWhenCreatedAtAnyDepth(
            function () : Throwable {
                try {
                    (new ReflectionClass(Generator::class))->newInstanceArgs([]);
                } catch (Throwable $e) {
                    return $e;
                }

                $this->fail('expected the engine to refuse');
            },
        );
    }

    public function testBuildWithConstructorThatThrowsAnEarlierBuildFailurePropagates() : void
    {
        try {
            (new Definition('no.such.class'))->buildInstance($this->ioc);
            $this->fail('expected a ServiceThrowable');
        } catch (ServiceThrowable $failure) {
        }

        FakeHeldFailureService::$failure = $failure;
        $definition = new Definition(FakeHeldFailureService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the earlier failure');
        } catch (Throwable $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testBuildWithConstructorThatRethrowsANestedRefusalPropagates() : void
    {
        $definition = new Definition(FakeRethrownRefusalService::class);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the nested refusal');
        } catch (Throwable $e) {
            $this->assertSame(\Error::class, $e::class);
            $this->assertStringContainsString('Generator', $e->getMessage());
        }
    }

    public function testBuildWithConstructorThatThrowsAHeldRefusalPropagates() : void
    {
        $this->assertPropagatesWhenCreatedAtAnyDepth(
            function () : Throwable {
                try {
                    (new ReflectionClass(Generator::class))->newInstance();
                } catch (Throwable $e) {
                    return $e;
                }

                $this->fail('expected the engine to refuse');
            },
        );
    }

    public function testBuildWithConstructorThatThrowsOneFromAnotherNewInstanceMethodPropagates() : void
    {
        $this->assertPropagatesWhenCreatedAtAnyDepth(
            fn () : Throwable => (new FakeInstancer())->newInstance(),
        );
    }

    /**
     * @param callable() : Throwable $create
     */
    protected function assertPropagatesWhenCreatedAtAnyDepth(
        callable $create,
    ) : void
    {
        $definition = new Definition(FakeHeldFailureService::class);
        $deepen = function (int $levels) use (&$deepen, $create) : Throwable {
            return $levels === 0 ? $create() : $deepen($levels - 1);
        };

        foreach (range(0, 12) as $levels) {
            $failure = $deepen($levels);
            FakeHeldFailureService::$failure = $failure;

            try {
                $definition->buildInstance($this->ioc);
                $this->fail('expected the constructor exception');
            } catch (Throwable $e) {
                $this->assertSame($failure, $e, "created {$levels} calls deep");
            }
        }
    }

    public function testBuildWithConstructorThatIsResumedWithAThrowablePropagates() : void
    {
        $definition = new Definition(FakeSuspendingService::class);
        $failure = new RuntimeException('resumed with a failure');
        $fiber = new Fiber(fn () => $definition->buildInstance($this->ioc));
        $fiber->start();

        try {
            $fiber->throw($failure);
            $this->fail('expected the thrown exception');
        } catch (Throwable $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testBuildWithAutoloaderThatThrowsPropagates() : void
    {
        $definition = new Definition('ServiceInterop\Impl\Fake\FakeAutoloadFails');
        $failure = new RuntimeException('autoload failed');

        $autoload = function (string $class) use ($failure) : void {
            throw $failure;
        };

        spl_autoload_register($autoload);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the autoload exception');
        } catch (Throwable $e) {
            $this->assertSame($failure, $e);
        } finally {
            spl_autoload_unregister($autoload);
        }
    }

    public function testBuildWithAutoloaderFailingForAPropertyDefaultPropagates() : void
    {
        $this->assertDefaultAutoloadFailurePropagates(
            FakeAutoloadingDefaultService::class,
        );
    }

    public function testBuildWithConstructorAndAutoloaderFailingForAPropertyDefaultPropagates() : void
    {
        $this->assertDefaultAutoloadFailurePropagates(
            FakeAutoloadingDefaultConstructorService::class,
        );
    }

    /**
     * @param class-string $class
     */
    protected function assertDefaultAutoloadFailurePropagates(string $class) : void
    {
        $definition = new Definition($class);
        $failure = new RuntimeException('autoload failed');

        $autoload = function (string $name) use ($failure) : void {
            if ($name === 'ServiceInterop\Impl\Fake\FakeNoSuchDefaultClass') {
                throw $failure;
            }
        };

        spl_autoload_register($autoload);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the autoload exception');
        } catch (Throwable $e) {
            $this->assertSame($failure, $e);
        } finally {
            spl_autoload_unregister($autoload);
        }
    }

    public function testBuildWithClassWhoseParentIsMissingPropagates() : void
    {
        $class = 'ServiceInterop\Impl\Fake\FakeParentMissing';
        $file = tempnam(sys_get_temp_dir(), 'service');
        $this->assertNotFalse($file);

        file_put_contents(
            $file,
            '<?php namespace ServiceInterop\Impl\Fake; '
                . 'class FakeParentMissing extends FakeNoSuchParent {}',
        );

        $definition = new Definition($class);

        $autoload = function (string $name) use ($class, $file) : void {
            if ($name === $class) {
                require_once $file;
            }
        };

        spl_autoload_register($autoload);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected an Error');
        } catch (Throwable $e) {
            $this->assertSame(\Error::class, $e::class);
            $this->assertStringContainsString('FakeNoSuchParent', $e->getMessage());
        } finally {
            spl_autoload_unregister($autoload);
            unlink($file);
        }
    }

    public function testBuildWithClassFileThatDoesNotParsePropagates() : void
    {
        $class = 'ServiceInterop\Impl\Fake\FakeParseError';
        $file = tempnam(sys_get_temp_dir(), 'service');
        $this->assertNotFalse($file);
        file_put_contents($file, '<?php class {');
        $definition = new Definition($class);

        $autoload = function (string $name) use ($class, $file) : void {
            if ($name === $class) {
                require_once $file;
            }
        };

        spl_autoload_register($autoload);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected a ParseError');
        } catch (Throwable $e) {
            $this->assertSame(ParseError::class, $e::class);
        } finally {
            spl_autoload_unregister($autoload);
            unlink($file);
        }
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
        $failure = new RuntimeException('factory failed');
        $definition->setFactory(fn (IocContainer $ioc) : object => throw $failure);

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the factory exception');
        } catch (Throwable $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testBuildWithFactoryOfTheWrongTypePropagatesTypeError() : void
    {
        $definition = new Definition(FakeService::class);

        /** @phpstan-ignore argument.type (intentionally wrong parameter type) */
        $definition->setFactory(fn (FakeService $service) : object => $service);

        $this->expectException(TypeError::class);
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

    public function testBuildWithAbstractClassWithConstructor() : void
    {
        $definition = new Definition(FakeAbstractConstructorService::class);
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

    public function testBuildWithExtenderExceptionPropagates() : void
    {
        $definition = new Definition(FakeService::class);
        $failure = new RuntimeException('extender failed');

        $definition->addExtender(
            fn (IocContainer $ioc, object $service) : object => throw $failure,
        );

        try {
            $definition->buildInstance($this->ioc);
            $this->fail('expected the extender exception');
        } catch (Throwable $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testBuildWithExtenderOfTheWrongTypePropagatesTypeError() : void
    {
        $definition = new Definition(FakeService::class);

        $definition->addExtender(
            fn (FakeService $service, IocContainer $ioc) : object => $service,
        );

        $this->expectException(TypeError::class);
        $definition->buildInstance($this->ioc);
    }

    public function testBuildExtenderReturningNonObjectKeepsService() : void
    {
        $given = [];
        $definition = new Definition(FakeService::class);

        foreach (['not an object', true, false, 0, 1.5, []] as $value) {
            $definition->addExtender(
                function (
                    IocContainer $ioc,
                    FakeService $service,
                ) use (&$given, $value) : mixed {
                    $given[] = $service;
                    return $value;
                },
            );
        }

        $service = $definition->buildInstance($this->ioc);

        $this->assertInstanceOf(FakeService::class, $service);
        $this->assertCount(6, $given);

        foreach ($given as $object) {
            $this->assertSame($service, $object);
        }
    }

    public function testBuildExtenderReturningNonObjectKeepsTheObjectItWasGiven() : void
    {
        $definition = new Definition(FakeService::class);

        $definition->addExtender(
            fn (IocContainer $ioc, FakeService $service) : FakeDecorator
                => new FakeDecorator($service),
        );

        $definition->addExtender(
            fn (IocContainer $ioc, FakeDecorator $decorator) : bool => false,
        );

        $this->assertInstanceOf(
            FakeDecorator::class,
            $definition->buildInstance($this->ioc),
        );
    }

    public function testBuildWithExtenderThatTakesTheServiceByReference() : void
    {
        $definition = new Definition(FakeService::class);

        $definition->addExtender(
            function (IocContainer $ioc, object &$service) : void {
                $service = new FakeDecorator($service);
            },
        );

        $this->assertInstanceOf(
            FakeService::class,
            $definition->buildInstance($this->ioc),
        );
    }

    public function testBuildWithExtenderThatAssignsANonObjectByReference() : void
    {
        $definition = new Definition(FakeService::class);

        $definition->addExtender(
            function (IocContainer $ioc, mixed &$service) : void {
                $service = 'not an object';
            },
        );

        $this->assertInstanceOf(
            FakeService::class,
            $definition->buildInstance($this->ioc),
        );
    }

    public function testBuildWithExtenderThatTakesTheContainerByReference() : void
    {
        $definition = new Definition(FakeService::class);
        $passed = [];

        $definition->addExtender(
            function (mixed &$ioc, object $service) use (&$passed) : void {
                $passed[] = $ioc;
                $ioc = new FakeContainer();
            },
        );

        $definition->addExtender(
            function (IocContainer $ioc, object $service) use (&$passed) : void {
                $passed[] = $ioc;
            },
        );

        $definition->buildInstance($this->ioc);
        $this->assertSame([$this->ioc, $this->ioc], $passed);
    }
}
