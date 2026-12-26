<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use Fiber;
use IocInterop\Interface\IocContainer;
use IocInterop\Interface\IocThrowable;
use ReflectionProperty;
use RuntimeException;
use ServiceInterop\Impl\Fake\FakeCaptiveFactories;
use ServiceInterop\Impl\Fake\FakeCurrentUserProvider;
use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceTypeAliases;
use Throwable;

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
        ?Throwable $then = null,
    ) : void
    {
        $this->services
            ->definition($serviceName)
            ->setLifetime($lifetime)
            ->setFactory(
                function (IocContainer $ioc) use ($dependency, $then) : object {
                    try {
                        $ioc->getService($dependency);
                    } catch (IocThrowable) {
                    }

                    if ($then !== null) {
                        throw $then;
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
     */
    protected function assertCaptive(string $serviceName, string $message) : void
    {
        try {
            $this->container->getService($serviceName);
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                "Captive service dependency: {$message}",
                $e->getMessage(),
            );
        }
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

    public function testCaughtCaptiveStillFailsTheBuild() : void
    {
        $this->defineCatching('mailer', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED);
        $this->assertCaptive('mailer', 'mailer (SINGLETON) -> user (SCOPED)');
        $this->assertFalse($this->services->hasInstance('mailer'));
    }

    public function testCaughtCaptiveFailsEachBuildAroundIt() : void
    {
        $this->defineCatching('controller', ServiceLifetime::SCOPED, 'mailer');
        $this->defineCatching('mailer', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED);
        $this->assertCaptive('controller', 'mailer (SINGLETON) -> user (SCOPED)');
        $this->assertFalse($this->services->hasInstance('controller'));
    }

    public function testAnotherFailureAfterACaughtCaptiveIsItsPrevious() : void
    {
        $failure = new RuntimeException('mailer failed');

        $this->defineCatching(
            'mailer',
            ServiceLifetime::SINGLETON,
            'user',
            $failure,
        );

        $this->define('user', ServiceLifetime::SCOPED);

        try {
            $this->container->getService('mailer');
            $this->fail('expected an IocThrowable');
        } catch (IocThrowable $e) {
            $this->assertSame(
                'Captive service dependency: mailer (SINGLETON) -> user (SCOPED)',
                $e->getMessage(),
            );

            $this->assertSame($failure, $e->getPrevious());
        }
    }

    public function testFixedSingletonBuildsAfterACaughtCaptive() : void
    {
        $this->defineCatching('mailer', ServiceLifetime::SINGLETON, 'user');
        $this->define('user', ServiceLifetime::SCOPED);
        $this->assertCaptive('mailer', 'mailer (SINGLETON) -> user (SCOPED)');

        $this->services
            ->definition('user')
            ->setLifetime(ServiceLifetime::SINGLETON);

        $this->assertInstanceOf(
            FakeService::class,
            $this->container->getService('mailer'),
        );
    }

    public function testCloneStartsWithNoCaptives() : void
    {
        $kept = null;
        $this->define('user', ServiceLifetime::SCOPED);

        $this->services
            ->definition('mailer')
            ->setLifetime(ServiceLifetime::SINGLETON)
            ->setFactory(
                function (IocContainer $ioc) use (&$kept) : object {
                    try {
                        $ioc->getService('user');
                    } catch (IocThrowable) {
                    }

                    $kept = clone $ioc;
                    return new FakeService();
                },
            );

        $this->assertCaptive('mailer', 'mailer (SINGLETON) -> user (SCOPED)');
        $this->assertInstanceOf(LifetimeCheckingContainer::class, $kept);

        $this->assertSame(
            [],
            (new ReflectionProperty($kept, 'captives'))->getValue($kept),
        );

        $this->assertSame(
            [],
            (new ReflectionProperty($kept, 'resolving'))->getValue($kept),
        );
    }

    public function testUnserializedCopyStartsWithNoCaptives() : void
    {
        // a trace without arguments serializes; one holding closures does not
        $ignoreArgs = ini_set('zend.exception_ignore_args', '1');

        try {
            $this->services
                ->definition('user')
                ->setFactory([FakeCaptiveFactories::class, 'user']);

            $this->services
                ->definition('mailer')
                ->setLifetime(ServiceLifetime::SINGLETON)
                ->setFactory([FakeCaptiveFactories::class, 'mailer']);

            FakeCaptiveFactories::$serialized = null;
            $this->assertCaptive('mailer', 'mailer (SINGLETON) -> user (SCOPED)');
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }

        $copy = unserialize((string) FakeCaptiveFactories::$serialized);
        $this->assertInstanceOf(LifetimeCheckingContainer::class, $copy);

        $this->assertSame(
            [],
            (new ReflectionProperty($copy, 'captives'))->getValue($copy),
        );

        $this->assertSame(
            [],
            (new ReflectionProperty($copy, 'resolving'))->getValue($copy),
        );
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
