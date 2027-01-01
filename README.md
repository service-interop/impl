# service-interop/impl

[![PDS Skeleton](https://img.shields.io/badge/pds-skeleton-blue.svg?style=flat-square)](https://github.com/php-pds/skeleton)
[![PDS Composer Script Names](https://img.shields.io/badge/pds-composer--script--names-blue?style=flat-square)](https://github.com/php-pds/composer-script-names)

Reference implementations of the [Service-Interop][] interfaces for PHP 8.4+,
with an [Ioc-Interop][] container that obtains its services from them.

## Installation

```
composer require service-interop/impl
```

## Usage

### Registering services

Register services in a [_ServiceProvider_][] of your own:

```php
use IocInterop\Interface\IocContainer;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceProvider;
use ServiceInterop\Interface\ServiceRegistry;

class AppProvider implements ServiceProvider
{
    public function registerServices(ServiceRegistry $services) : void
    {
        // a factory gets the container
        $services->definition(PDO::class)
            ->setFactory(fn (IocContainer $ioc) : PDO => new PDO('sqlite::memory:'))
            ->setLifetime(ServiceLifetime::SINGLETON);

        $services->definition(UserRepository::class)
            ->setFactory(fn (IocContainer $ioc) : UserRepository => new UserRepository(
                $this->getTypedServiceOrThrow($ioc, PDO::class),
            ));

        // an extender gets the container, then the service
        $services->definition(Logger::class)
            ->addExtender(function (IocContainer $ioc, Logger $logger) : void {
                $logger->level = 'debug';
            });

        $services->setAlias('users', UserRepository::class);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function getTypedServiceOrThrow(
        IocContainer $ioc,
        string $class,
    ) : object
    {
        $service = $ioc->getService($class);

        if (! $service instanceof $class) {
            throw new \RuntimeException("Service '{$class}' is not a {$class}");
        }

        return $service;
    }
}
```

Since `getService()` returns `object`, the factory fetches `PDO` through a
helper that checks its class before passing it to the constructor.

### Getting a container

Give the providers to a `ContainerFactory`, which runs them once, and ask it
for a container for each request:

```php
use ServiceInterop\Impl\ContainerFactory;
use ServiceInterop\Impl\Services;

$containerFactory = new ContainerFactory(new Services(), new AppProvider());

$ioc = $containerFactory->newContainer();
$users = $ioc->getService('users');
$logger = $ioc->getService(Logger::class);
```

### Lifetimes

A definition's lifetime sets which calls share the service it builds:

- `SCOPED`, the default: calls to any container from the same factory, until the
  next `newContainer()` call. Every `newContainer()` call clears the `SCOPED`
  instances, the first one included, so a provider sets an instance meant for
  every request as `SINGLETON`.
- `SINGLETON`: calls to any container from the same factory.
- `TRANSIENT`: none; each `getService()` call builds a new one.

The containers share the factory's registry, so a factory serves one request
at a time.

### Classes without a factory

A definition without a factory calls the constructor of its class, or of the
service name as a class, with no arguments, so a class whose constructor
requires arguments fails to build. `hasService()` still returns true for that
class, since a subclass may autowire it. To autowire, extend `Definition` and
override `newInstanceOf()`, then extend `Services` so that `newDefinition()`
returns that subclass, built for `$this->getAlias($serviceName)` so that the
registry still follows aliases.

## Errors

The registry and definitions throw a `ServiceException`. While a definition
builds a service, an error from the factory, an extender, the constructor, the
autoloader, or PHP creating the object passes through unchanged. A container
that cannot return a service throws an `IocThrowable`. One thrown during the
build, such as by a dependency, passes through unchanged; any other failure is
wrapped in a `ContainerException`, with the cause as its previous exception:

```php
use IocInterop\Interface\IocThrowable;

try {
    $ioc->getService('does-not-exist');
} catch (IocThrowable $e) {
    // ...
}
```

A circular dependency throws a `ContainerException` that names the path, as in
`Circular service dependency: A -> B -> A`.

## Checking lifetimes

To check lifetimes, such as while developing or in tests, use a
`LifetimeCheckingContainerFactory` in place of the `ContainerFactory`:

```php
use ServiceInterop\Impl\LifetimeCheckingContainerFactory;

$checkingFactory = new LifetimeCheckingContainerFactory(
    new Services(),
    new AppProvider(),
);
```

Its containers throw a `ContainerException` when a `SINGLETON` being built
fetches a `SCOPED` service, directly or through `TRANSIENT` services built for
it, since the `SINGLETON` would keep that service past its request. The message
names the path from the innermost `SINGLETON`, as in `Captive service
dependency: AuditLog (SINGLETON) -> CurrentUser (SCOPED)`.

If the `SCOPED` service also fails to build, as one that needs the current
request does before there is one, that failure is the previous exception, a
circular dependency included. As with a cycle, a factory that catches the
exception hides it and builds its service without that dependency. A name that
`hasService()` says cannot be built, such as an abstract class or a name that is
not a class, fails with its own error instead. So does a build that fails before
it loads its class, such as one in a `Definition` subclass; the captive error
appears once that build succeeds.

A name with neither an instance nor a definition is built under the default
lifetime, so a `SINGLETON` that fetches an unconfigured class is flagged too,
marked `(SCOPED by default)`; a definition that gives that class a `SINGLETON`
or `TRANSIENT` lifetime clears the error. A `SINGLETON` can still reach a
`SCOPED` service through an intermediary that fetches it on each call, since
that fetch happens outside any build. The check covers only the builds in the
fiber that fetches the service, so a fiber that a `SINGLETON`'s factory starts
or resumes is not checked against that `SINGLETON`.

## Fibers and coroutines

Each fiber has its own record of the services it is building, so two fibers can
build the same service at once. A build also checks the records of fibers still
running beneath it, so it detects a cycle through a fiber it started.

A build inside a fiber does not check the record kept outside any fiber, because
an event loop waiting there, as Revolt's does, starts fibers that are not part
of that build. A waiting build, in a suspended fiber or in such an event loop,
is not counted in any cycle: a cycle through a task it waits on goes undetected,
and each such task starts the build again. A cycle through a fiber that a build
outside any fiber starts, and that does not wait, is detected one build later. A
clone or an unserialized copy starts with an empty record, so it does not see a
build in progress, and a cycle through a clone goes undetected.

Swoole coroutines are not PHP fibers, so they all share the record kept outside
any fiber. While one coroutine waits in a build, another that fetches the same
service gets a `ContainerException` for a circular dependency. Under a
`LifetimeCheckingContainer`, one that fetches a `SCOPED` service while another
builds a `SINGLETON` gets one for a captive dependency. Giving each coroutine
its own container over one shared registry keeps their records apart, and the
registry still shares `SINGLETON` instances.

If another fiber, or the build itself, sets an instance under a shared service's
name while the service is being built, the container keeps that instance and
discards the object the build returns. If that instance was set with a lifetime
other than the definition's, that `getService()` call throws a
`ContainerException`, but the instance stays set and later calls return it. If
the name becomes an alias during the build, the container throws a
`ContainerException`.

## Classes

| Interface                 | Implementation       |
| ------------------------- | -------------------- |
| _ServiceDefinition_       | `Definition`         |
| _ServiceLifetime_         | `Lifetime`           |
| _ServiceRegistry_         | `Services`           |
| _ServiceRegistryFactory_  | `ServicesFactory`    |
| _ServiceThrowable_        | `ServiceException`   |
| _IocContainer_            | `Container`          |
| _IocContainerFactory_     | `ContainerFactory`   |
| _IocThrowable_            | `ContainerException` |

All classes are in the `ServiceInterop\Impl` namespace. There is no
_ServiceProvider_ class; applications write their own.
`LifetimeCheckingContainer` and `LifetimeCheckingContainerFactory` extend
`Container` and `ContainerFactory` with the lifetime check.

See the [Service-Interop][] and [Ioc-Interop][] interface packages for the
full specifications.

[Service-Interop]: https://github.com/service-interop/interface
[Ioc-Interop]: https://github.com/ioc-interop/interface
[_ServiceProvider_]: https://github.com/service-interop/interface#serviceprovider
