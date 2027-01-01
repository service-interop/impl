# service-interop/impl

[![PDS Skeleton](https://img.shields.io/badge/pds-skeleton-blue.svg?style=flat-square)](https://github.com/php-pds/skeleton)
[![PDS Composer Script Names](https://img.shields.io/badge/pds-composer--script--names-blue?style=flat-square)](https://github.com/php-pds/composer-script-names)

Reference implementations of the [Service-Interop][] interfaces for PHP 8.4+,
along with an [Ioc-Interop][] container that gets its services from them.

## Installation

Install this package via [Composer][]:

```
composer require service-interop/impl
```

## Usage

### Registering Services

Register your services in a [_ServiceProvider_][] of your own, like so:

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

Because `getService()` returns an `object`, the example factory fetches its
`PDO` through a helper that checks the class before passing it to the
constructor.

### Getting a Container

Pass your providers to a _ContainerFactory_, which runs them once. Then get a
new container from it for each request:

```php
use ServiceInterop\Impl\ContainerFactory;
use ServiceInterop\Impl\Services;

$containerFactory = new ContainerFactory(new Services(), new AppProvider());

$ioc = $containerFactory->newContainer();
$users = $ioc->getService('users');
$logger = $ioc->getService(Logger::class);
```

### Lifetimes

The lifetime on a definition determines which calls share the service it builds:

- `SCOPED` (the default) shares the service across all containers from the same
  factory, until the next `newContainer()` call. Every `newContainer()` call
  clears the `SCOPED` instances, including the first call, so set an instance
  meant for every request as a `SINGLETON`.

- `SINGLETON` shares the service across all containers from the same factory.

- `TRANSIENT` shares nothing; each `getService()` call builds a new instance.

All the containers share the factory's registry, so a factory serves only one
request at a time.

### Classes Without a Factory

A definition without a factory instantiates its class (or the service name as a
class) by calling its constructor with no arguments, so a class whose
constructor requires arguments will fail to build. However, `hasService()` still
returns true for that class, since a subclass might autowire it.

To autowire constructor arguments, extend _Definition_ and override
`newInstanceOf()`; then extend _Services_ so that `newDefinition()` returns your
subclass, built for `$this->getAlias($serviceName)` so that the registry still
follows aliases.

## Errors

The registry and definitions throw a _ServiceException_. However, while a
definition builds a service, any error from the factory, an extender, the
constructor, the autoloader, or PHP itself creating the object passes through
unchanged.

A container that cannot return a service throws an _IocThrowable_. An
_IocThrowable_ from the build itself (e.g. from a dependency) passes through
unchanged; any other failure is wrapped in a _ContainerException_, with the
cause as its previous exception. Catch the _IocThrowable_ marker interface
instead of the concrete exception, like so:

```php
use IocInterop\Interface\IocThrowable;

try {
    $ioc->getService('does-not-exist');
} catch (IocThrowable $e) {
    // ...
}
```

A circular dependency throws a _ContainerException_ that names the dependency
path, e.g. `Circular service dependency: A -> B -> A`.

## Checking Lifetimes

To check service lifetimes while developing or testing, use a
_LifetimeCheckingContainerFactory_ in place of the _ContainerFactory_:

```php
use ServiceInterop\Impl\LifetimeCheckingContainerFactory;

$checkingFactory = new LifetimeCheckingContainerFactory(
    new Services(),
    new AppProvider(),
);
```

Its containers throw a _ContainerException_ when a `SINGLETON` being built
fetches a `SCOPED` service, whether directly or through `TRANSIENT` services
built for it. (The `SINGLETON` would otherwise keep that `SCOPED` service past
the end of its request.) The message names the dependency path from the
innermost `SINGLETON`, e.g. `Captive service dependency: AuditLog (SINGLETON) ->
CurrentUser (SCOPED)`.

Further details:

- If the `SCOPED` service also fails to build (e.g. because it needs the current
  request and there is none yet) that failure becomes the previous exception;
  this includes a circular dependency.

- As with a circular dependency, a factory that catches the exception hides it,
  and builds its service without that dependency.

- A name that `hasService()` says cannot be built (e.g. an abstract class, or a
  name that is not a class) fails with its own error instead. So does a build
  that fails before it loads its class (e.g. in a _Definition_ subclass); the
  captive error shows up once that build succeeds.

- A name with no instance and no definition is built under the default lifetime,
  so a `SINGLETON` that fetches an unconfigured class is flagged too, marked
  `(SCOPED by default)`. Give that class a definition with a `SINGLETON` or
  `TRANSIENT` lifetime to clear the error.

- A `SINGLETON` can still reach a `SCOPED` service through an intermediary that
  fetches it on each call, since that fetch happens outside any build.

- The check covers only the builds in the fiber that fetches the service, so a
  fiber that a `SINGLETON` factory starts or resumes is not checked against that
  `SINGLETON`.

## Fibers and Coroutines

Each fiber keeps its own record of the services it is building, so two fibers
can build the same service at the same time. A build also checks the records of
fibers still running beneath it, so it will detect a cycle through a fiber it
started.

Cycle detection has these limits:

- A build inside a fiber does not check the record kept outside any fiber,
  because an event loop waiting there (as with Revolt) starts fibers that are
  not part of that build.

- A waiting build, whether in a suspended fiber or in such an event loop, is not
  counted in any cycle. A cycle through a task it waits on goes undetected, and
  each such task starts the build again.

- A cycle through a fiber that a build outside any fiber starts, and that does
  not wait, is detected one build later.

- A clone or an unserialized copy starts with an empty record, so it does not
  see a build in progress, and a cycle through a clone goes undetected.

Swoole coroutines are not PHP fibers, so they all share the record kept outside
any fiber. While one coroutine waits in a build, another that fetches the same
service gets a _ContainerException_ for a circular dependency; under a
_LifetimeCheckingContainer_, one that fetches a `SCOPED` service while another
builds a `SINGLETON` gets one for a captive dependency. To avoid that, give each
coroutine its own container over one shared registry; this keeps their records
apart, and the registry still shares `SINGLETON` instances.

If another fiber (or the build itself) sets an instance under a shared service's
name while the service is being built, the container keeps that instance and
discards the object the build returns. If that instance was set with a lifetime
other than the definition's, that `getService()` call throws a
_ContainerException_, but the instance stays set and later calls return it. If
the name becomes an alias during the build, the container throws a
_ContainerException_.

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
_ServiceProvider_ class; you write your own. The _LifetimeCheckingContainer_ and
_LifetimeCheckingContainerFactory_ classes extend _Container_ and
_ContainerFactory_ with the lifetime check.

See the [Service-Interop][] and [Ioc-Interop][] interface packages for the full
specifications.

[Service-Interop]: https://github.com/service-interop/interface
[Ioc-Interop]: https://github.com/ioc-interop/interface
[_ServiceProvider_]: https://github.com/service-interop/interface#serviceprovider
[Composer]: https://getcomposer.org
