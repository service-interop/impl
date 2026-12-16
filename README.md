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
        $services->getDefinition(PDO::class)
            ->setFactory(fn (IocContainer $ioc) : PDO => new PDO('sqlite::memory:'))
            ->setLifetime(ServiceLifetime::SINGLETON);

        $services->getDefinition(UserRepository::class)
            ->setFactory(fn (IocContainer $ioc) : UserRepository => new UserRepository(
                $ioc->getService(PDO::class),
            ));

        // an extender gets the container, then the service
        $services->getDefinition(Logger::class)
            ->addExtender(function (IocContainer $ioc, Logger $logger) : void {
                $logger->level = 'debug';
            });

        $services->setAlias('users', UserRepository::class);
    }
}
```

Give the providers to a `ContainerFactory`, which runs them once, and ask it
for a container for each request:

```php
use ServiceInterop\Impl\ContainerFactory;
use ServiceInterop\Impl\Registry;

$containerFactory = new ContainerFactory(new Registry(), new AppProvider());

$ioc = $containerFactory->newContainer();
$users = $ioc->getService('users');
$logger = $ioc->getService(Logger::class);
```

A definition's lifetime decides which calls share the service it builds:

- `SCOPED`, the default: calls to the same container. Each `newContainer()`
  call clears these instances, so the next request builds its own.
- `SINGLETON`: calls to any container from the same factory.
- `TRANSIENT`: none; each `getService()` call builds a new one.

The containers share the factory's registry, so a factory serves one request
at a time.

A definition without a factory builds its class, or the service name as a
class, by calling a constructor that takes no arguments. To autowire
constructor arguments, extend `Definition` and override `newInstanceOf()`,
and extend `Registry` to return that class from `newDefinition()`.

The registry and definitions throw a `ServiceException`. A container that
cannot return a service throws a `ContainerException`, with the cause as its
previous exception:

```php
use IocInterop\Interface\IocThrowable;

try {
    $ioc->getService('does-not-exist');
} catch (IocThrowable $e) {
    // ...
}
```

## Classes

| Interface                 | Implementation       |
| ------------------------- | -------------------- |
| _ServiceDefinition_       | `Definition`         |
| _ServiceLifetime_         | `Lifetime`           |
| _ServiceRegistry_         | `Registry`           |
| _ServiceRegistryFactory_  | `RegistryFactory`    |
| _ServiceThrowable_        | `ServiceException`   |
| _IocContainer_            | `Container`          |
| _IocContainerFactory_     | `ContainerFactory`   |
| _IocThrowable_            | `ContainerException` |

All classes are in the `ServiceInterop\Impl` namespace. There is no
_ServiceProvider_ class; applications write their own.

See the [Service-Interop][] and [Ioc-Interop][] interface packages for the
full specifications.

[Service-Interop]: https://github.com/service-interop/interface
[Ioc-Interop]: https://github.com/ioc-interop/interface
[_ServiceProvider_]: https://github.com/service-interop/interface#serviceprovider
