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

`getService()` returns `object`, so the factory asks through a helper that
checks the class before passing the service to a typed parameter.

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

A definition's lifetime decides which calls share the service it builds:

- `SCOPED`, the default: calls to any container from the same factory, until
  the next `newContainer()` call clears these instances so the next request
  builds its own. The first `newContainer()` call also clears a `SCOPED`
  instance that a provider sets, so a provider sets an instance meant for every
  request as `SINGLETON`.
- `SINGLETON`: calls to any container from the same factory.
- `TRANSIENT`: none; each `getService()` call builds a new one.

The containers share the factory's registry, so a factory serves one request
at a time.

A definition without a factory builds its class, or the service name as a
class, by calling its constructor with no arguments, which fails for a
constructor that requires arguments. `hasService()` still returns true for such
a class, since a subclass may autowire it. To autowire constructor arguments,
extend `Definition` and override `newInstanceOf()`, and extend `Services` to
return that class from `newDefinition()`, built for
`$this->getAlias($serviceName)` so that the registry still follows aliases.

The registry and definitions throw a `ServiceException`. When a definition
builds a service, an error from the factory, an extender, the constructor,
autoloading the class, or PHP creating the object passes through as it is. A
container that cannot return a service throws an `IocThrowable`. One thrown
while building the service, such as from a dependency, passes through as it is;
any other failure comes as a `ContainerException` with the cause as its previous
exception:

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

Each fiber keeps its own record of the services it is building, so two fibers
can build the same service at once. A build also checks the records of fibers
still running beneath it, so a cycle through a fiber started while building a
service is detected.

A build inside a fiber does not check the record kept outside any fiber, since
an event loop run there to wait, as Revolt runs one, starts fibers that are not
part of that build. A build that is waiting, in a suspended fiber or in such an
event loop, counts toward no cycle, so a cycle through a task the build waits on
is not detected, and each such task starts the build again. A cycle through a
fiber started by a build outside any fiber, where that fiber does not wait, is
detected one build later. A clone, or an unserialized copy, starts with no
record, so a clone taken while building a service does not see that build, and a
cycle through a clone is not detected.

Swoole coroutines are not PHP fibers, so they all share the record kept outside
any fiber. While one coroutine waits in a build, another that fetches the same
service throws a `ContainerException` for a circular dependency. Under a
`LifetimeCheckingContainer`, one that fetches a `SCOPED` service while another
is building a `SINGLETON` throws one for a captive dependency. A container for
each coroutine, over one shared registry, keeps their records apart and still
shares `SINGLETON` instances through the registry.

For a shared service, an instance set under its name while it is being built, by
another fiber or by the build itself, is the one kept, and the object the build
returns is discarded. If that instance was set under a lifetime other than the
definition's, `getService()` throws a `ContainerException` for that call, the
instance stays set, and later calls return it. If its name becomes an alias
while it is being built, the container throws a `ContainerException`.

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
dependency: AuditLog (SINGLETON) -> CurrentUser (SCOPED)`. When the `SCOPED`
service also fails to build, as one that needs the current request does before
there is one, that failure is attached as the previous exception, a circular
dependency included. As with a cycle, a factory that catches the exception hides
it, and builds its service without that dependency. A name that `hasService()`
says cannot be built at all, such as an abstract class or a name that is not a
class, fails with its own error instead of the captive one. So does a build
that fails before it loads its class, as a `Definition` subclass might; the
captive error comes once that build succeeds. A name with neither
an instance nor a definition is built under the default lifetime, so a
`SINGLETON` that fetches an unconfigured class is flagged too, marked
`(SCOPED by default)`; a definition giving that class a `SINGLETON` or
`TRANSIENT` lifetime settles it. A `SINGLETON` can still reach a `SCOPED`
service through an intermediary that fetches it each time it is asked, since
that fetch happens outside any build. The check covers only the builds in the
fiber that fetches the service, so a fiber that a `SINGLETON`'s factory starts
or resumes is not checked against that `SINGLETON`.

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
