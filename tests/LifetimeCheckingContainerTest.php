<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use Fiber;
use IocInterop\Interface\IocContainer;
use IocInterop\Interface\IocThrowable;
use LogicException;
use RuntimeException;
use ServiceInterop\Impl\Fake\FakeAbstractService;
use ServiceInterop\Impl\Fake\FakeCurrentUserProvider;
use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Impl\Fake\FakeThrowingService;
use ServiceInterop\Impl\Fake\FakeUnloadedService;
use ServiceInterop\Interface\ServiceDefinition;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceTypeAliases;

/**
 * @phpstan-import-type service_lifetime_string from ServiceTypeAliases
 */
class LifetimeCheckingContainerTest extends \PHPUnit\Framework\TestCase
{
    protected Services $services;

    protected IocContainer $container;

    protected function setUp() : void
    {
        $this->services = new Services();
        $this->container = new LifetimeCheckingContainer($this->services);
    }

    /**
     * @param non-empty-string $dependency
     */
    protected function fetching(string $dependency) : \Closure
    {
        return function (IocContainer $ioc) use ($dependency) : object {
            $ioc->getService($dependency);
            return new FakeService();
        };
    }

    /**
     * @param non-empty-string $serviceName
     * @param service_lifetime_string $lifetime
     * @param non-empty-string $dependency
     */
    protected function defineCatching(
        string $serviceName,
        string $lifetime,
        string $dependency,
    ) : void
    {
        $this->services
            ->definition($serviceName)
            ->setLifetime($lifetime)
            ->setFactory(
                function (IocContainer $ioc) use ($dependency) : object {
                    try {
                        $ioc->getService($dependency);
                    } catch (IocThrowable) {
                    }

                    return new FakeService();
                },
            );
    }

    /**
     * @param non-empty-string $serviceName
     * @param service_lifetime_string $lifetime
     * @param ?non-empty-string $dependency
     */
    protected function define(
        string $serviceName,
        string $lifetime,
        ?string $dependency = null,
    ) : void
    {
        $definition = $this->services
            ->definition($serviceName)
            ->setLifetime($lifetime);

        $definition->setFactory(
            $dependency === null
                ? fn (IocContainer $ioc) : object => new FakeService()
                : $this->fetching($dependency),
        );
    }

    /**
     * @param non-empty-string $serviceName
     * @param Fiber<mixed, mixed, mixed, mixed> $task
     */
    protected function defineResuming(string $serviceName, Fiber $task) : void
    {
        // a scheduler running inside the SINGLETON's build resumes the task
        $this->services
            ->definition($serviceName)
            ->setLifetime(ServiceLifetime::SINGLETON)
            ->setFactory(
                function (IocContainer $ioc) use ($task) : object {
                    $task->resume();
                    return new FakeService();
                },
            );
    }

    /**
     * @param Fiber<mixed, mixed, mixed, mixed> $task
     */
    protected function assertResumedTaskPasses(Fiber $task) : void
    {
        $this->defineResuming('app', $task);
        $app = new Fiber(fn () => $this->container->getService('app'));
        $app->start();
        $this->assertTrue($task->isTerminated());
        $this->assertInstanceOf(FakeService::class, $task->getReturn());
        $this->assertTrue($app->isTerminated());
    }

    /**
     * @param non-empty-string $serviceName
     */
    protected function assertCaptive(
        string $serviceName,
        string $message,
    ) : IocThrowable
    {
        try {
            $this->container->getService($serviceName);
        } catch (IocThrowable $e) {
            $this->assertSame(
                "Captive service dependency: {$message}",
                $e->getMessage(),
            );

            return $e;
        }

        $this->fail('expected an IocThrowable');
    }

    /**
     * Returns a registry whose definitions build a class through $build.
     *
     * @param \Closure(string) : object $build
     */
    protected function servicesBuilding(\Closure $build) : Services
    {
        return new class ($build) extends Services {
            /**
             * @param \Closure(string) : object $build
             */
            public function __construct(protected \Closure $build)
            {
            }

            public function newDefinition(string $serviceName) : ServiceDefinition
            {
                return new class ($serviceName, $this->build) extends Definition {
                    /**
                     * @param non-empty-string $serviceName
                     * @param \Closure(string) : object $build
                     */
                    public function __construct(
                        string $serviceName,
                        protected \Closure $build,
                    ) {
                        parent::__construct($serviceName);
                    }

                    protected function newInstanceOf(
                        IocContainer $ioc,
                        string $class,
                    ) : object
                    {
                        return ($this->build)($class);
                    }
                };
            }
        };
    }

    protected function useServices(Services $services) : void
    {
        $this->services = $services;
        $this->container = new LifetimeCheckingContainer($services);
    }

    public function testSingletonRetainingScopedDefinition() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED);
        $this->assertCaptive('mailer', 'mailer (SINGLETON) -> user (SCOPED)');
    }

    public function testSingletonRetainingScopedInstance() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'request');

        $this->services
            ->setInstance('request', new FakeService(), ServiceLifetime::SCOPED);

        $this->assertCaptive('mailer', 'mailer (SINGLETON) -> request (SCOPED)');
    }

    public function testScopedInstanceOverASingletonDefinitionIsFlagged() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'request');
        $this->define('request', ServiceLifetime::SINGLETON);

        $this->services
            ->setInstance('request', new FakeService(), ServiceLifetime::SCOPED);

        $this->assertCaptive('mailer', 'mailer (SINGLETON) -> request (SCOPED)');
    }

    public function testSingletonInstanceOverAScopedDefinitionPasses() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'config');
        $this->define('config', ServiceLifetime::SCOPED);

        $this->services
            ->setInstance('config', new FakeService(), ServiceLifetime::SINGLETON);

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('mailer'),
        );
    }

    public function testTransientBetweenPassesTheSingletonThrough() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'helper');
        $this->define('helper', ServiceLifetime::TRANSIENT, 'user');
        $this->define('user', ServiceLifetime::SCOPED);

        $this->assertCaptive(
            'mailer',
            'mailer (SINGLETON) -> helper (TRANSIENT) -> user (SCOPED)',
        );
    }

    public function testInnermostSingletonIsNamed() : void
    {
        $this->define('app', ServiceLifetime::SINGLETON, 'mailer');
        $this->define('mailer', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED);
        $this->assertCaptive('app', 'mailer (SINGLETON) -> user (SCOPED)');
    }

    public function testExtenderFetchingScoped() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON);
        $this->define('user', ServiceLifetime::SCOPED);

        $this->services->definition('mailer')->addExtender(
            function (IocContainer $ioc, object $mailer) : object {
                $ioc->getService('user');
                return $mailer;
            },
        );

        $this->assertCaptive('mailer', 'mailer (SINGLETON) -> user (SCOPED)');
    }

    public function testAliasIsReportedByItsFinalName() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'current-user');
        $this->define('user', ServiceLifetime::SCOPED);
        $this->services->setAlias('current-user', 'user');
        $this->assertCaptive('mailer', 'mailer (SINGLETON) -> user (SCOPED)');
    }

    public function testUnconfiguredClassIsFlaggedAsScopedByDefault() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, FakeService::class);

        $this->assertCaptive(
            'mailer',
            'mailer (SINGLETON) -> ' . FakeService::class . ' (SCOPED by default)',
        );
    }

    public function testNumericServiceNames() : void
    {
        $this->define('123', ServiceLifetime::SINGLETON, '456');
        $this->define('456', ServiceLifetime::SCOPED);
        $this->assertCaptive('123', '123 (SINGLETON) -> 456 (SCOPED)');
    }

    public function testFlaggedSingletonIsNotKept() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED);
        $this->assertCaptive('mailer', 'mailer (SINGLETON) -> user (SCOPED)');
        $this->assertFalse($this->services->hasInstance('mailer'));
        $this->assertCaptive('mailer', 'mailer (SINGLETON) -> user (SCOPED)');
    }

    public function testAllowedRetentions() : void
    {
        // a SCOPED retains anything
        $this->define('controller', ServiceLifetime::SCOPED, 'user');
        $this->define('user', ServiceLifetime::SCOPED, 'config');
        $this->define('config', ServiceLifetime::SINGLETON, 'clock');

        // a SINGLETON retains a SINGLETON or a TRANSIENT
        $this->define('clock', ServiceLifetime::TRANSIENT);

        // a TRANSIENT fetched directly lives as long as its caller
        $this->define('helper', ServiceLifetime::TRANSIENT, 'user');

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('controller'),
        );

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('helper'),
        );
    }

    public function testIntermediaryPasses() : void
    {
        $this->define('user', ServiceLifetime::SCOPED);

        $this->services
            ->definition('current-user')
            ->setLifetime(ServiceLifetime::SINGLETON)
            ->setFactory(
                fn (IocContainer $ioc) : object
                    => new FakeCurrentUserProvider($ioc),
            );

        $this->define('mailer', ServiceLifetime::SINGLETON, 'current-user');
        $this->container->getService('mailer');

        // the provider fetches the current user when asked, outside any build
        $provider = $this->container->getService('current-user');
        $this->assertInstanceOf(FakeCurrentUserProvider::class, $provider);
        $this->assertSame($this->container->getService('user'), $provider->get());
    }

    public function testContainerDoesNotCheck() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED);
        $container = new Container($this->services);

        $this->assertInstanceOf(
            FakeService::class,
            $container->getService('mailer'),
        );
    }

    public function testMissingNameGetsItsOwnError() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'NoSuchThing');

        try {
            $this->container->getService('mailer');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                "Cannot get service 'NoSuchThing': Cannot build service "
                    . "'NoSuchThing': 'NoSuchThing' is not a class",
                $e->getMessage(),
            );
        }
    }

    public function testRegistryRefusingAfterAFailedBuildKeepsTheBuildError() : void
    {
        $this->assertLaterRegistryFailureKeepsTheBuildError(
            fn (int $call) : \Throwable
                => new ServiceException("refused on call {$call}"),
        );
    }

    public function testRegistryThrowingAfterAFailedBuildKeepsTheBuildError() : void
    {
        $this->assertLaterRegistryFailureKeepsTheBuildError(
            fn (int $call) : \Throwable
                => new RuntimeException("broke on call {$call}"),
        );
    }

    /**
     * @param \Closure(int) : \Throwable $failure
     */
    protected function assertLaterRegistryFailureKeepsTheBuildError(
        \Closure $failure,
    ) : void
    {
        // newDefinition() succeeds for the lifetime lookup and the build, then fails
        $services = new class ($failure) extends Services {
            public int $calls = 0;

            /**
             * @param \Closure(int) : \Throwable $failure
             */
            public function __construct(protected \Closure $failure)
            {
            }

            public function newDefinition(string $serviceName) : ServiceDefinition
            {
                if ($serviceName === 'x' && ++ $this->calls > 2) {
                    throw ($this->failure)($this->calls);
                }

                return parent::newDefinition($serviceName);
            }
        };

        $services->definition('app')
            ->setLifetime(ServiceLifetime::SINGLETON)
            ->setFactory($this->fetching('x'));

        try {
            (new LifetimeCheckingContainer($services))->getService('app');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                "Cannot get service 'x': Cannot build service 'x': "
                    . "'x' is not a class",
                $e->getMessage(),
            );
        }
    }

    public function testBuildFailingBeforeItLoadsTheClassGetsItsOwnError() : void
    {
        $failure = new RuntimeException('no config');

        $this->useServices(
            $this->servicesBuilding(fn (string $class) : object => throw $failure),
        );

        $this->define(
            'app',
            ServiceLifetime::SINGLETON,
            FakeUnloadedService::class,
        );

        $this->assertFalse(class_exists(FakeUnloadedService::class, false));

        try {
            $this->container->getService('app');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                "Cannot get service '"
                    . FakeUnloadedService::class
                    . "': no config",
                $e->getMessage(),
            );

            $this->assertSame($failure, $e->getPrevious());
        }
    }

    public function testCheckDoesNotAutoloadAClassTheFailedBuildNeverAskedFor() : void
    {
        $this->useServices(
            $this->servicesBuilding(
                fn (string $class) : object
                    => throw new RuntimeException('no config'),
            ),
        );

        $this->define('app', ServiceLifetime::SINGLETON, 'FakeNoSuchClass');
        $calls = 0;

        $autoload = function (string $class) use (&$calls) : void {
            if ($class === 'FakeNoSuchClass') {
                $calls ++;
                throw new LogicException('autoload failed');
            }
        };

        spl_autoload_register($autoload);

        try {
            $this->container->getService('app');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                "Cannot get service 'FakeNoSuchClass': no config",
                $e->getMessage(),
            );
        } finally {
            spl_autoload_unregister($autoload);
        }

        $this->assertSame(0, $calls);
    }

    public function testCaptiveCheckInsideAnAutoloaderRunsItOnce() : void
    {
        $this->define('user', ServiceLifetime::SCOPED);
        $this->defineCatching('app', ServiceLifetime::SINGLETON, 'user');
        $calls = 0;

        $autoload = function (string $class) use (&$calls) : void {
            if ($class === 'FakeLazyClass') {
                $calls ++;
                $this->container->getService('app');
            }
        };

        // prepending compacts the stack, so this one is not first and no gap precedes it
        $first = function (string $class) : void {
        };

        spl_autoload_register($first, true, true);
        spl_autoload_register($autoload);

        try {
            class_exists('FakeLazyClass');
        } finally {
            spl_autoload_unregister($autoload);
            spl_autoload_unregister($first);
        }

        $this->assertSame(1, $calls);
    }

    public function testFailingAutoloaderRunsOnceUnderASingleton() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'FakeNoSuchClass');
        $calls = 0;

        $autoload = function (string $class) use (&$calls) : void {
            if ($class === 'FakeNoSuchClass') {
                $calls ++;
                throw new RuntimeException("autoload {$calls}");
            }
        };

        spl_autoload_register($autoload);

        try {
            $this->container->getService('mailer');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                "Cannot get service 'FakeNoSuchClass': autoload 1",
                $e->getMessage(),
            );
        } finally {
            spl_autoload_unregister($autoload);
        }

        $this->assertSame(1, $calls);
    }

    public function testSilentAutoloaderRunsOnceUnderASingleton() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'FakeNoSuchClass');
        $calls = 0;

        $autoload = function (string $class) use (&$calls) : void {
            if ($class === 'FakeNoSuchClass') {
                $calls ++;
            }
        };

        spl_autoload_register($autoload);

        try {
            $this->container->getService('mailer');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                "Cannot get service 'FakeNoSuchClass': Cannot build service "
                    . "'FakeNoSuchClass': 'FakeNoSuchClass' is not a class",
                $e->getMessage(),
            );
        } finally {
            spl_autoload_unregister($autoload);
        }

        $this->assertSame(1, $calls);
    }

    public function testAbstractClassGetsItsOwnError() : void
    {
        $this->define('mailer', ServiceLifetime::SINGLETON, 'user');

        $this->services
            ->definition('user')
            ->setLifetime(ServiceLifetime::SCOPED)
            ->setClass(FakeAbstractService::class);

        try {
            $this->container->getService('mailer');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertStringStartsWith(
                "Cannot get service 'user'",
                $e->getMessage(),
            );

            $this->assertStringNotContainsString('Captive', $e->getMessage());
        }
    }

    public function testFactoryCatchingTheCaptiveErrorHidesIt() : void
    {
        $this->defineCatching('mailer', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED);

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('mailer'),
        );

        $this->assertTrue($this->services->hasInstance('mailer'));
    }

    public function testScopedBuildResumedDuringASingletonBuildIsNotFlagged() : void
    {
        $this->define('user', ServiceLifetime::SCOPED);

        $this->services
            ->definition('controller')
            ->setLifetime(ServiceLifetime::SCOPED)
            ->setFactory(
                function (IocContainer $ioc) : object {
                    Fiber::suspend();
                    $ioc->getService('user');
                    return new FakeService();
                },
            );

        $task = new Fiber(fn () => $this->container->getService('controller'));
        $task->start();
        $this->assertResumedTaskPasses($task);
    }

    public function testFailedScopedBuildIsTheCaptiveErrorsPrevious() : void
    {
        // a SCOPED service that needs the request, which no one has set yet
        $this->define('app', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED, 'request');
        $e = $this->assertCaptive('app', 'app (SINGLETON) -> user (SCOPED)');

        $this->assertSame(
            "Cannot get service 'request': Cannot build service 'request': "
                . "'request' is not a class",
            $e->getPrevious()?->getMessage(),
        );
    }

    public function testThrowingScopedFactoryIsTheCaptiveErrorsPrevious() : void
    {
        $failure = new RuntimeException('no session');
        $this->define('app', ServiceLifetime::SINGLETON, 'user');

        $this->services
            ->definition('user')
            ->setLifetime(ServiceLifetime::SCOPED)
            ->setFactory(fn (IocContainer $ioc) : object => throw $failure);

        $e = $this->assertCaptive('app', 'app (SINGLETON) -> user (SCOPED)');
        $this->assertSame($failure, $e->getPrevious());
    }

    public function testThrowingScopedConstructorIsTheCaptiveErrorsPrevious() : void
    {
        $this->define(
            'app',
            ServiceLifetime::SINGLETON,
            FakeThrowingService::class,
        );

        $e = $this->assertCaptive(
            'app',
            'app (SINGLETON) -> '
                . FakeThrowingService::class
                . ' (SCOPED by default)',
        );

        $this->assertSame('constructor failed', $e->getPrevious()?->getMessage());
    }

    public function testCycleFromTheSingletonIsTheCaptiveErrorsPrevious() : void
    {
        $this->define('app', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED, 'app');
        $e = $this->assertCaptive('app', 'app (SINGLETON) -> user (SCOPED)');

        $this->assertSame(
            'Circular service dependency: app -> user -> app',
            $e->getPrevious()?->getMessage(),
        );
    }

    public function testCycleFromTheScopedServiceIsTheCaptiveErrorsPrevious() : void
    {
        $this->define('app', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED, 'app');
        $e = $this->assertCaptive('user', 'app (SINGLETON) -> user (SCOPED)');

        $this->assertSame(
            'Circular service dependency: user -> app -> user',
            $e->getPrevious()?->getMessage(),
        );
    }

    public function testFailedBuildOutsideAnySingletonKeepsItsOwnError() : void
    {
        $this->services
            ->definition('user')
            ->setFactory(
                fn (IocContainer $ioc) : object
                    => throw new RuntimeException('no session'),
            );

        try {
            $this->container->getService('user');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                "Cannot get service 'user': no session",
                $e->getMessage(),
            );
        }
    }

    public function testServiceBuiltBeyondWhatHasServiceSaysIsChecked() : void
    {
        // a definition that binds the abstract class to a concrete one
        $definition = new class (FakeAbstractService::class) extends Definition {
            protected function newInstanceOf(
                IocContainer $ioc,
                string $class,
            ) : object
            {
                return new FakeService();
            }
        };

        $this->services->setDefinition($definition);

        $this->define(
            'app',
            ServiceLifetime::SINGLETON,
            FakeAbstractService::class,
        );

        $this->assertCaptive(
            'app',
            'app (SINGLETON) -> ' . FakeAbstractService::class . ' (SCOPED)',
        );
    }

    public function testScopedBuildBetweenIsNamedAsTheCaptive() : void
    {
        $this->define('app', ServiceLifetime::SINGLETON, 'controller');
        $this->define('controller', ServiceLifetime::SCOPED, 'user');
        $this->define('user', ServiceLifetime::SCOPED);
        $e = $this->assertCaptive('app', 'app (SINGLETON) -> controller (SCOPED)');

        // the controller may keep the user, so its own build succeeds
        $this->assertNull($e->getPrevious());
    }

    public function testTransientBuildResumedDuringASingletonBuildIsNotFlagged() : void
    {
        $this->define('user', ServiceLifetime::SCOPED);

        $this->services
            ->definition('controller')
            ->setLifetime(ServiceLifetime::TRANSIENT)
            ->setFactory(
                function (IocContainer $ioc) : object {
                    Fiber::suspend();
                    $ioc->getService('user');
                    return new FakeService();
                },
            );

        $task = new Fiber(fn () => $this->container->getService('controller'));
        $task->start();
        $this->assertResumedTaskPasses($task);
    }

    public function testTaskResumedDuringASingletonBuildIsNotFlagged() : void
    {
        $this->define('user', ServiceLifetime::SCOPED);

        $task = new Fiber(
            function () : object {
                Fiber::suspend();
                return $this->container->getService('user');
            },
        );

        $task->start();
        $this->assertResumedTaskPasses($task);
    }

    public function testScopedNameBuiltInTwoFibersIsNotFlagged() : void
    {
        $this->define('user', ServiceLifetime::SCOPED);
        $waiting = true;

        // the first build waits; the second fetches the SINGLETON
        $this->services
            ->definition('controller')
            ->setLifetime(ServiceLifetime::SCOPED)
            ->setFactory(
                function (IocContainer $ioc) use (&$waiting) : object {
                    if ($waiting) {
                        $waiting = false;
                        Fiber::suspend();
                        $ioc->getService('user');
                    } else {
                        $ioc->getService('app');
                    }

                    return new FakeService();
                },
            );

        $task = new Fiber(fn () => $this->container->getService('controller'));
        $task->start();
        $this->defineResuming('app', $task);
        $other = new Fiber(fn () => $this->container->getService('controller'));
        $other->start();
        $this->assertTrue($task->isTerminated());
        $this->assertTrue($other->isTerminated());
    }

    public function testSingletonBuiltInAFiberIsChecked() : void
    {
        $this->define('app', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED);
        $fiber = new Fiber(fn () => $this->container->getService('app'));

        try {
            $fiber->start();
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                'Captive service dependency: app (SINGLETON) -> user (SCOPED)',
                $e->getMessage(),
            );
        }
    }

    public function testSuspendedSingletonBuildIsNotOnTheCallStack() : void
    {
        $this->services
            ->definition('mailer')
            ->setLifetime(ServiceLifetime::SINGLETON)
            ->setFactory(
                function (IocContainer $ioc) : object {
                    Fiber::suspend();
                    return new FakeService();
                },
            );

        $this->define('user', ServiceLifetime::SCOPED);
        $fiber = new Fiber(fn () => $this->container->getService('mailer'));
        $fiber->start();

        // the mailer's build is suspended, so this fetch is not part of it
        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('user'),
        );

        $fiber->resume();
        $this->assertTrue($fiber->isTerminated());
    }
}
