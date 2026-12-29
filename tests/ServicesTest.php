<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Interface\ServiceDefinition;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceThrowable;

class ServicesTest extends \PHPUnit\Framework\TestCase
{
    protected Services $services;

    protected function setUp() : void
    {
        $this->services = new Services();
    }

    public function testInstance() : void
    {
        $service = new FakeService();
        $this->assertFalse($this->services->hasInstance('foo'));

        $this->services->setInstance('foo', $service, ServiceLifetime::SCOPED);
        $this->assertTrue($this->services->hasInstance('foo'));
        $this->assertSame($service, $this->services->getInstance('foo'));

        $this->services->unsetInstance('foo');
        $this->assertFalse($this->services->hasInstance('foo'));
    }

    public function testSingletonInstance() : void
    {
        $service = new FakeService();
        $this->services->setInstance('foo', $service, ServiceLifetime::SINGLETON);
        $this->assertTrue($this->services->hasInstance('foo'));
        $this->assertSame($service, $this->services->getInstance('foo'));

        $this->services->unsetInstance('foo');
        $this->assertFalse($this->services->hasInstance('foo'));
    }

    public function testGetInstanceWithoutInstance() : void
    {
        $this->expectException(ServiceThrowable::class);
        $this->services->getInstance('foo');
    }

    public function testSetInstanceTransient() : void
    {
        $this->expectException(ServiceThrowable::class);

        $this->services
            ->setInstance('foo', new FakeService(), ServiceLifetime::TRANSIENT);
    }

    public function testSetInstanceInvalidLifetime() : void
    {
        $this->expectException(ServiceThrowable::class);

        /** @phpstan-ignore argument.type (intentionally invalid lifetime) */
        $this->services->setInstance('foo', new FakeService(), 'scoped');
    }

    public function testSetInstanceReplacesUnderSameLifetime() : void
    {
        $first = new FakeService();
        $second = new FakeService();

        $this->services->setInstance('foo', $first, ServiceLifetime::SINGLETON);
        $this->services->setInstance('foo', $second, ServiceLifetime::SINGLETON);

        $this->assertSame($second, $this->services->getInstance('foo'));
    }

    public function testSetInstanceUnderOtherLifetimeThrows() : void
    {
        $first = new FakeService();
        $this->services->setInstance('foo', $first, ServiceLifetime::SCOPED);

        try {
            $this->services
                ->setInstance('foo', new FakeService(), ServiceLifetime::SINGLETON);

            $this->fail('Expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            // the original instance is left in place
            $this->assertSame($first, $this->services->getInstance('foo'));
        }
    }

    public function testChangeLifetimeAfterUnset() : void
    {
        $second = new FakeService();

        $this->services
            ->setInstance('foo', new FakeService(), ServiceLifetime::SCOPED);

        $this->services->unsetInstance('foo');
        $this->services->setInstance('foo', $second, ServiceLifetime::SINGLETON);

        // a SINGLETON survives the clearing of SCOPED instances
        $this->services->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertSame($second, $this->services->getInstance('foo'));
    }

    public function testChangeLifetimeAfterUnsetInstances() : void
    {
        $second = new FakeService();

        $this->services
            ->setInstance('foo', new FakeService(), ServiceLifetime::SCOPED);

        $this->services->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertFalse($this->services->hasInstance('foo'));
        $this->services->setInstance('foo', $second, ServiceLifetime::SINGLETON);
        $this->assertSame($second, $this->services->getInstance('foo'));
    }

    public function testUnsetInstances() : void
    {
        $scoped = new FakeService();
        $singleton = new FakeService();
        $this->services->setInstance('scoped', $scoped, ServiceLifetime::SCOPED);

        $this->services
            ->setInstance('singleton', $singleton, ServiceLifetime::SINGLETON);

        $this->services->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertFalse($this->services->hasInstance('scoped'));
        $this->assertSame($singleton, $this->services->getInstance('singleton'));

        $this->services->unsetInstances(ServiceLifetime::SINGLETON);
        $this->assertFalse($this->services->hasInstance('singleton'));
    }

    public function testUnsetInstancesTransient() : void
    {
        $service = new FakeService();
        $this->services->setInstance('foo', $service, ServiceLifetime::SCOPED);
        $this->services->unsetInstances(ServiceLifetime::TRANSIENT);
        $this->assertSame($service, $this->services->getInstance('foo'));
    }

    public function testUnsetInstancesUnknownLifetime() : void
    {
        // the interface does not allow validation here, so nothing matches
        $service = new FakeService();
        $this->services->setInstance('foo', $service, ServiceLifetime::SCOPED);

        /** @phpstan-ignore argument.type (intentionally unknown lifetime) */
        $this->services->unsetInstances('scoped');

        $this->assertSame($service, $this->services->getInstance('foo'));
    }

    public function testDefinition() : void
    {
        $this->assertFalse($this->services->hasDefinition('foo'));

        $definition = new Definition('foo');
        $this->services->setDefinition($definition);
        $this->assertTrue($this->services->hasDefinition('foo'));
        $this->assertSame($definition, $this->services->getDefinition('foo'));

        $this->services->unsetDefinition('foo');
        $this->assertFalse($this->services->hasDefinition('foo'));
    }

    public function testSetDefinitionReplaces() : void
    {
        $this->services->setDefinition(new Definition('foo'));
        $definition = new Definition('foo');
        $this->services->setDefinition($definition);
        $this->assertSame($definition, $this->services->getDefinition('foo'));
    }

    public function testGetDefinitionWithoutDefinition() : void
    {
        $this->expectException(ServiceThrowable::class);
        $this->services->getDefinition('foo');
    }

    public function testDefinitionCreatesAndRetains() : void
    {
        $definition = $this->services->definition('foo');
        $this->assertSame('foo', $definition->getServiceName());
        $this->assertTrue($this->services->hasDefinition('foo'));
        $this->assertSame($definition, $this->services->getDefinition('foo'));
        $this->assertSame($definition, $this->services->definition('foo'));
    }

    public function testNewDefinitionIsNotRetained() : void
    {
        $first = $this->services->newDefinition('foo');
        $second = $this->services->newDefinition('foo');

        $this->assertInstanceOf(ServiceDefinition::class, $first);
        $this->assertSame('foo', $first->getServiceName());
        $this->assertNotSame($first, $second);
        $this->assertFalse($this->services->hasDefinition('foo'));
    }

    public function testSetInstanceKeepsTheDefinition() : void
    {
        $definition = new Definition('foo');
        $this->services->setDefinition($definition);

        $this->services
            ->setInstance('foo', new FakeService(), ServiceLifetime::SINGLETON);

        $this->assertSame($definition, $this->services->getDefinition('foo'));
        $this->assertSame(ServiceLifetime::SCOPED, $definition->getLifetime());
    }

    public function testUnsetInstanceKeepsTheDefinition() : void
    {
        $definition = new Definition('foo');
        $this->services->setDefinition($definition);

        $this->services
            ->setInstance('foo', new FakeService(), ServiceLifetime::SCOPED);

        $this->services->unsetInstance('foo');
        $this->assertSame($definition, $this->services->getDefinition('foo'));
    }

    public function testUnsetInstancesKeepsTheDefinitions() : void
    {
        $definition = new Definition('foo');
        $this->services->setDefinition($definition);

        $this->services
            ->setInstance('foo', new FakeService(), ServiceLifetime::SCOPED);

        $this->services->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertSame($definition, $this->services->getDefinition('foo'));
    }

    public function testDefinitionSetsThroughSetDefinition() : void
    {
        $services = new class extends Services {
            /** @var string[] */
            public array $set = [];

            public function setDefinition(ServiceDefinition $definition) : void
            {
                $this->set[] = $definition->getServiceName();
                parent::setDefinition($definition);
            }
        };

        $services->definition('foo');
        $services->definition('foo');
        $this->assertSame(['foo'], $services->set);
    }

    public function testDefinitionKeepsTheInstance() : void
    {
        $service = new FakeService();
        $this->services->setInstance('foo', $service, ServiceLifetime::SCOPED);

        $this->services->definition('foo');
        $this->assertSame($service, $this->services->getInstance('foo'));
    }

    public function testSetDefinitionKeepsTheInstance() : void
    {
        $service = new FakeService();
        $this->services->setInstance('foo', $service, ServiceLifetime::SINGLETON);

        $this->services->setDefinition(new Definition('foo'));
        $this->assertSame($service, $this->services->getInstance('foo'));

        // the instance keeps its SINGLETON lifetime
        $this->services->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertSame($service, $this->services->getInstance('foo'));
    }

    public function testUnsetDefinitionKeepsTheInstance() : void
    {
        $service = new FakeService();
        $this->services->setInstance('foo', $service, ServiceLifetime::SCOPED);
        $this->services->setDefinition(new Definition('foo'));

        $this->services->unsetDefinition('foo');
        $this->assertSame($service, $this->services->getInstance('foo'));
    }

    public function testAlias() : void
    {
        $this->assertFalse($this->services->hasAlias('foo'));

        $this->services->setAlias('foo', 'bar');
        $this->assertTrue($this->services->hasAlias('foo'));
        $this->assertSame('bar', $this->services->getAlias('foo'));

        $this->services->unsetAlias('foo');
        $this->assertFalse($this->services->hasAlias('foo'));
    }

    public function testGetAliasWithoutAlias() : void
    {
        $this->assertSame('foo', $this->services->getAlias('foo'));
    }

    public function testGetAliasFollowsChain() : void
    {
        $this->services->setAlias('foo', 'bar');
        $this->services->setAlias('bar', 'baz');
        $this->services->setAlias('baz', 'dib');

        $this->assertSame('dib', $this->services->getAlias('foo'));
        $this->assertSame('dib', $this->services->getAlias('bar'));
    }

    public function testSetAliasToItself() : void
    {
        $this->expectException(ServiceThrowable::class);
        $this->services->setAlias('foo', 'foo');
    }

    public function testSetAliasCycle() : void
    {
        $this->services->setAlias('foo', 'bar');
        $this->services->setAlias('bar', 'baz');

        try {
            $this->services->setAlias('baz', 'foo');
            $this->fail('Expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            // the cycle was not added
            $this->assertFalse($this->services->hasAlias('baz'));
        }
    }

    public function testSetAliasCycleWhenRepointingAnAlias() : void
    {
        $this->services->setAlias('foo', 'bar');
        $this->services->setAlias('bar', 'baz');

        try {
            // foo ends at baz, but passes through bar on the way
            $this->services->setAlias('bar', 'foo');
            $this->fail('Expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            // the alias keeps its old target
            $this->assertSame('baz', $this->services->getAlias('bar'));
        }
    }

    public function testSetAliasReplacesWithoutCycle() : void
    {
        $this->services->setAlias('foo', 'bar');
        $this->services->setAlias('foo', 'baz');
        $this->assertSame('baz', $this->services->getAlias('foo'));
    }

    public function testHasInstanceFollowsAlias() : void
    {
        $this->services
            ->setInstance('bar', new FakeService(), ServiceLifetime::SCOPED);

        $this->services->setAlias('foo', 'bar');
        $this->assertTrue($this->services->hasInstance('foo'));
    }

    public function testGetInstanceFollowsAlias() : void
    {
        $service = new FakeService();
        $this->services->setInstance('bar', $service, ServiceLifetime::SCOPED);
        $this->services->setAlias('foo', 'bar');
        $this->assertSame($service, $this->services->getInstance('foo'));
    }

    public function testSetInstanceFollowsAlias() : void
    {
        $service = new FakeService();
        $this->services->setAlias('foo', 'bar');
        $this->services->setInstance('foo', $service, ServiceLifetime::SCOPED);

        $this->services->unsetAlias('foo');
        $this->assertSame($service, $this->services->getInstance('bar'));
        $this->assertFalse($this->services->hasInstance('foo'));
    }

    public function testUnsetInstanceFollowsAlias() : void
    {
        $this->services
            ->setInstance('bar', new FakeService(), ServiceLifetime::SCOPED);

        $this->services->setAlias('foo', 'bar');
        $this->services->unsetInstance('foo');
        $this->assertFalse($this->services->hasInstance('bar'));
    }

    public function testGetInstanceLifetime() : void
    {
        $this->services
            ->setInstance('foo', new FakeService(), ServiceLifetime::SINGLETON);

        $this->assertSame(
            ServiceLifetime::SINGLETON,
            $this->services->getInstanceLifetime('foo'),
        );
    }

    public function testGetInstanceLifetimeWithoutInstance() : void
    {
        $this->expectException(ServiceThrowable::class);
        $this->services->getInstanceLifetime('foo');
    }

    public function testGetInstanceLifetimeWithOnlyADefinition() : void
    {
        $this->services->definition('foo')->setLifetime(ServiceLifetime::SINGLETON);
        $this->expectException(ServiceThrowable::class);
        $this->services->getInstanceLifetime('foo');
    }

    public function testGetInstanceLifetimeOverADefinition() : void
    {
        $this->services->definition('foo')->setLifetime(ServiceLifetime::SCOPED);

        $this->services
            ->setInstance('foo', new FakeService(), ServiceLifetime::SINGLETON);

        $this->assertSame(
            ServiceLifetime::SINGLETON,
            $this->services->getInstanceLifetime('foo'),
        );
    }

    public function testGetInstanceLifetimeFollowsAlias() : void
    {
        $this->services
            ->setInstance('bar', new FakeService(), ServiceLifetime::SINGLETON);

        $this->services->setAlias('foo', 'bar');

        $this->assertSame(
            ServiceLifetime::SINGLETON,
            $this->services->getInstanceLifetime('foo'),
        );
    }

    public function testHasDefinitionFollowsAlias() : void
    {
        $this->services->setDefinition(new Definition('bar'));
        $this->services->setAlias('foo', 'bar');
        $this->assertTrue($this->services->hasDefinition('foo'));
    }

    public function testGetDefinitionFollowsAlias() : void
    {
        $definition = new Definition('bar');
        $this->services->setDefinition($definition);
        $this->services->setAlias('foo', 'bar');

        $this->assertSame($definition, $this->services->getDefinition('foo'));
    }

    public function testDefinitionFollowsAlias() : void
    {
        $this->services->setAlias('foo', 'bar');
        $definition = $this->services->definition('foo');

        $this->assertSame('bar', $definition->getServiceName());
        $this->assertSame($definition, $this->services->getDefinition('bar'));
    }

    public function testNewDefinitionFollowsAlias() : void
    {
        $this->services->setAlias('foo', 'bar');

        $this->assertSame(
            'bar',
            $this->services->newDefinition('foo')->getServiceName(),
        );
    }

    public function testSetDefinitionRefusesAnAliasedServiceName() : void
    {
        $definition = new Definition('bar');
        $this->services->setDefinition($definition);
        $this->services->setAlias('foo', 'bar');

        try {
            $this->services->setDefinition(new Definition('foo'));
            $this->fail('Expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            $this->assertSame($definition, $this->services->getDefinition('bar'));
        }
    }

    public function testSetDefinitionAcceptsANewDefinitionMadeThroughAnAlias() : void
    {
        $this->services->setAlias('foo', 'bar');
        $definition = $this->services->newDefinition('foo');
        $this->services->setDefinition($definition);
        $this->assertSame($definition, $this->services->getDefinition('bar'));

        $this->services->unsetAlias('foo');
        $this->assertFalse($this->services->hasDefinition('foo'));
    }

    public function testUnsetDefinitionFollowsAlias() : void
    {
        $this->services->setDefinition(new Definition('bar'));
        $this->services->setAlias('foo', 'bar');
        $this->services->unsetDefinition('foo');
        $this->assertFalse($this->services->hasDefinition('bar'));
    }

    public function testSetAliasUnsetsTheInstanceAndDefinitionUnderTheName() : void
    {
        $singleton = new FakeService();

        $this->services
            ->setInstance('a', new FakeService(), ServiceLifetime::SCOPED);

        $this->services->setDefinition(new Definition('a'));
        $this->services->setInstance('b', $singleton, ServiceLifetime::SINGLETON);
        $this->services->setAlias('a', 'b');

        $this->services->unsetAlias('a');
        $this->assertFalse($this->services->hasInstance('a'));
        $this->assertFalse($this->services->hasDefinition('a'));
        $this->assertSame($singleton, $this->services->getInstance('b'));

        // the lifetime went with it, so a new lifetime does not conflict
        $this->services
            ->setInstance('a', new FakeService(), ServiceLifetime::SINGLETON);

        $this->assertTrue($this->services->hasInstance('a'));
    }

    public function testSetAliasRefusedLeavesTheEntriesUnderTheName() : void
    {
        $service = new FakeService();
        $definition = new Definition('p');
        $this->services->setInstance('p', $service, ServiceLifetime::SCOPED);
        $this->services->setDefinition($definition);
        $this->services->setAlias('q', 'p');

        try {
            $this->services->setAlias('p', 'q');
            $this->fail('Expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            $this->assertSame($service, $this->services->getInstance('p'));
            $this->assertSame($definition, $this->services->getDefinition('p'));
        }
    }

    public function testSetAliasAgainLeavesTheOldTargetsEntries() : void
    {
        $service = new FakeService();
        $definition = new Definition('b');
        $this->services->setInstance('b', $service, ServiceLifetime::SINGLETON);
        $this->services->setDefinition($definition);
        $this->services->setAlias('a', 'b');
        $this->services->setAlias('a', 'c');

        $this->assertSame($service, $this->services->getInstance('b'));
        $this->assertSame($definition, $this->services->getDefinition('b'));
    }

    public function testSetAliasLeavesTheNewTargetsEntries() : void
    {
        $service = new FakeService();
        $definition = new Definition('c');
        $this->services->setInstance('c', $service, ServiceLifetime::SINGLETON);
        $this->services->setDefinition($definition);
        $this->services->setAlias('a', 'c');

        $this->assertSame($service, $this->services->getInstance('a'));
        $this->assertSame($definition, $this->services->getDefinition('a'));
    }

    public function testNumericServiceNames() : void
    {
        $service = new FakeService();
        $this->services->setInstance('123', $service, ServiceLifetime::SCOPED);
        $this->assertTrue($this->services->hasInstance('123'));
        $this->assertSame($service, $this->services->getInstance('123'));

        $this->services->setAlias('456', '123');
        $this->assertSame('123', $this->services->getAlias('456'));

        $this->services->setAlias('789', '456');
        $this->assertSame('123', $this->services->getAlias('789'));

        $this->assertSame(
            '123',
            $this->services->definition('123')->getServiceName(),
        );

        $this->services->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertFalse($this->services->hasInstance('123'));
    }
}
