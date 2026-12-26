<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ServiceInterop\Impl\Fake\FakeService;
use ServiceInterop\Interface\ServiceDefinition;
use ServiceInterop\Interface\ServiceLifetime;
use ServiceInterop\Interface\ServiceThrowable;

class RegistryTest extends \PHPUnit\Framework\TestCase
{
    protected Registry $registry;

    protected function setUp() : void
    {
        $this->registry = new Registry();
    }

    public function testInstance() : void
    {
        $service = new FakeService();
        $this->assertFalse($this->registry->hasInstance('foo'));

        $this->registry->setInstance('foo', $service, ServiceLifetime::SCOPED);
        $this->assertTrue($this->registry->hasInstance('foo'));
        $this->assertSame($service, $this->registry->getInstance('foo'));

        $this->registry->unsetInstance('foo');
        $this->assertFalse($this->registry->hasInstance('foo'));
    }

    public function testSingletonInstance() : void
    {
        $service = new FakeService();
        $this->registry->setInstance('foo', $service, ServiceLifetime::SINGLETON);
        $this->assertTrue($this->registry->hasInstance('foo'));
        $this->assertSame($service, $this->registry->getInstance('foo'));

        $this->registry->unsetInstance('foo');
        $this->assertFalse($this->registry->hasInstance('foo'));
    }

    public function testGetInstanceWithoutInstance() : void
    {
        $this->expectException(ServiceThrowable::class);
        $this->registry->getInstance('foo');
    }

    public function testSetInstanceTransient() : void
    {
        $this->expectException(ServiceThrowable::class);

        $this->registry
            ->setInstance('foo', new FakeService(), ServiceLifetime::TRANSIENT);
    }

    public function testSetInstanceInvalidLifetime() : void
    {
        $this->expectException(ServiceThrowable::class);

        /** @phpstan-ignore argument.type (intentionally invalid lifetime) */
        $this->registry->setInstance('foo', new FakeService(), 'scoped');
    }

    public function testSetInstanceReplacesUnderSameLifetime() : void
    {
        $first = new FakeService();
        $second = new FakeService();

        $this->registry->setInstance('foo', $first, ServiceLifetime::SINGLETON);
        $this->registry->setInstance('foo', $second, ServiceLifetime::SINGLETON);

        $this->assertSame($second, $this->registry->getInstance('foo'));
    }

    public function testSetInstanceUnderOtherLifetimeThrows() : void
    {
        $first = new FakeService();
        $this->registry->setInstance('foo', $first, ServiceLifetime::SCOPED);

        try {
            $this->registry
                ->setInstance('foo', new FakeService(), ServiceLifetime::SINGLETON);

            $this->fail('Expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            // the original instance is left in place
            $this->assertSame($first, $this->registry->getInstance('foo'));
        }
    }

    public function testChangeLifetimeAfterUnset() : void
    {
        $second = new FakeService();

        $this->registry
            ->setInstance('foo', new FakeService(), ServiceLifetime::SCOPED);

        $this->registry->unsetInstance('foo');
        $this->registry->setInstance('foo', $second, ServiceLifetime::SINGLETON);

        // a SINGLETON survives the clearing of SCOPED instances
        $this->registry->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertSame($second, $this->registry->getInstance('foo'));
    }

    public function testChangeLifetimeAfterUnsetInstances() : void
    {
        $second = new FakeService();

        $this->registry
            ->setInstance('foo', new FakeService(), ServiceLifetime::SCOPED);

        $this->registry->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertFalse($this->registry->hasInstance('foo'));
        $this->registry->setInstance('foo', $second, ServiceLifetime::SINGLETON);
        $this->assertSame($second, $this->registry->getInstance('foo'));
    }

    public function testUnsetInstances() : void
    {
        $scoped = new FakeService();
        $singleton = new FakeService();
        $this->registry->setInstance('scoped', $scoped, ServiceLifetime::SCOPED);

        $this->registry
            ->setInstance('singleton', $singleton, ServiceLifetime::SINGLETON);

        $this->registry->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertFalse($this->registry->hasInstance('scoped'));
        $this->assertSame($singleton, $this->registry->getInstance('singleton'));

        $this->registry->unsetInstances(ServiceLifetime::SINGLETON);
        $this->assertFalse($this->registry->hasInstance('singleton'));
    }

    public function testUnsetInstancesTransient() : void
    {
        $service = new FakeService();
        $this->registry->setInstance('foo', $service, ServiceLifetime::SCOPED);
        $this->registry->unsetInstances(ServiceLifetime::TRANSIENT);
        $this->assertSame($service, $this->registry->getInstance('foo'));
    }

    public function testUnsetInstancesUnknownLifetime() : void
    {
        // the interface does not allow validation here, so nothing matches
        $service = new FakeService();
        $this->registry->setInstance('foo', $service, ServiceLifetime::SCOPED);

        /** @phpstan-ignore argument.type (intentionally unknown lifetime) */
        $this->registry->unsetInstances('scoped');

        $this->assertSame($service, $this->registry->getInstance('foo'));
    }

    public function testDefinition() : void
    {
        $this->assertFalse($this->registry->hasDefinition('foo'));

        $definition = new Definition('foo');
        $this->registry->setDefinition($definition);
        $this->assertTrue($this->registry->hasDefinition('foo'));
        $this->assertSame($definition, $this->registry->getDefinition('foo'));

        $this->registry->unsetDefinition('foo');
        $this->assertFalse($this->registry->hasDefinition('foo'));
    }

    public function testSetDefinitionReplaces() : void
    {
        $this->registry->setDefinition(new Definition('foo'));
        $definition = new Definition('foo');
        $this->registry->setDefinition($definition);
        $this->assertSame($definition, $this->registry->getDefinition('foo'));
    }

    public function testGetDefinitionWithoutDefinition() : void
    {
        $this->expectException(ServiceThrowable::class);
        $this->registry->getDefinition('foo');
    }

    public function testDefinitionCreatesAndRetains() : void
    {
        $definition = $this->registry->definition('foo');
        $this->assertSame('foo', $definition->getServiceName());
        $this->assertTrue($this->registry->hasDefinition('foo'));
        $this->assertSame($definition, $this->registry->getDefinition('foo'));
        $this->assertSame($definition, $this->registry->definition('foo'));
    }

    public function testNewDefinitionIsNotRetained() : void
    {
        $first = $this->registry->newDefinition('foo');
        $second = $this->registry->newDefinition('foo');

        $this->assertInstanceOf(ServiceDefinition::class, $first);
        $this->assertSame('foo', $first->getServiceName());
        $this->assertNotSame($first, $second);
        $this->assertFalse($this->registry->hasDefinition('foo'));
    }

    public function testSetInstanceKeepsTheDefinition() : void
    {
        $definition = new Definition('foo');
        $this->registry->setDefinition($definition);

        $this->registry
            ->setInstance('foo', new FakeService(), ServiceLifetime::SINGLETON);

        $this->assertSame($definition, $this->registry->getDefinition('foo'));
        $this->assertSame(ServiceLifetime::SCOPED, $definition->getLifetime());
    }

    public function testUnsetInstanceKeepsTheDefinition() : void
    {
        $definition = new Definition('foo');
        $this->registry->setDefinition($definition);

        $this->registry
            ->setInstance('foo', new FakeService(), ServiceLifetime::SCOPED);

        $this->registry->unsetInstance('foo');
        $this->assertSame($definition, $this->registry->getDefinition('foo'));
    }

    public function testUnsetInstancesKeepsTheDefinitions() : void
    {
        $definition = new Definition('foo');
        $this->registry->setDefinition($definition);

        $this->registry
            ->setInstance('foo', new FakeService(), ServiceLifetime::SCOPED);

        $this->registry->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertSame($definition, $this->registry->getDefinition('foo'));
    }

    public function testDefinitionSetsThroughSetDefinition() : void
    {
        $registry = new class extends Registry {
            /** @var string[] */
            public array $set = [];

            public function setDefinition(ServiceDefinition $definition) : void
            {
                $this->set[] = $definition->getServiceName();
                parent::setDefinition($definition);
            }
        };

        $registry->definition('foo');
        $registry->definition('foo');
        $this->assertSame(['foo'], $registry->set);
    }

    public function testDefinitionKeepsTheInstance() : void
    {
        $service = new FakeService();
        $this->registry->setInstance('foo', $service, ServiceLifetime::SCOPED);

        $this->registry->definition('foo');
        $this->assertSame($service, $this->registry->getInstance('foo'));
    }

    public function testSetDefinitionKeepsTheInstance() : void
    {
        $service = new FakeService();
        $this->registry->setInstance('foo', $service, ServiceLifetime::SINGLETON);

        $this->registry->setDefinition(new Definition('foo'));
        $this->assertSame($service, $this->registry->getInstance('foo'));

        // the instance keeps its SINGLETON lifetime
        $this->registry->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertSame($service, $this->registry->getInstance('foo'));
    }

    public function testUnsetDefinitionKeepsTheInstance() : void
    {
        $service = new FakeService();
        $this->registry->setInstance('foo', $service, ServiceLifetime::SCOPED);
        $this->registry->setDefinition(new Definition('foo'));

        $this->registry->unsetDefinition('foo');
        $this->assertSame($service, $this->registry->getInstance('foo'));
    }

    public function testAlias() : void
    {
        $this->assertFalse($this->registry->hasAlias('foo'));

        $this->registry->setAlias('foo', 'bar');
        $this->assertTrue($this->registry->hasAlias('foo'));
        $this->assertSame('bar', $this->registry->getAlias('foo'));

        $this->registry->unsetAlias('foo');
        $this->assertFalse($this->registry->hasAlias('foo'));
    }

    public function testGetAliasWithoutAlias() : void
    {
        $this->assertSame('foo', $this->registry->getAlias('foo'));
    }

    public function testGetAliasFollowsChain() : void
    {
        $this->registry->setAlias('foo', 'bar');
        $this->registry->setAlias('bar', 'baz');
        $this->registry->setAlias('baz', 'dib');

        $this->assertSame('dib', $this->registry->getAlias('foo'));
        $this->assertSame('dib', $this->registry->getAlias('bar'));
    }

    public function testSetAliasToItself() : void
    {
        $this->expectException(ServiceThrowable::class);
        $this->registry->setAlias('foo', 'foo');
    }

    public function testSetAliasCycle() : void
    {
        $this->registry->setAlias('foo', 'bar');
        $this->registry->setAlias('bar', 'baz');

        try {
            $this->registry->setAlias('baz', 'foo');
            $this->fail('Expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            // the cycle was not added
            $this->assertFalse($this->registry->hasAlias('baz'));
        }
    }

    public function testSetAliasCycleWhenRepointingAnAlias() : void
    {
        $this->registry->setAlias('foo', 'bar');
        $this->registry->setAlias('bar', 'baz');

        try {
            // foo ends at baz, but passes through bar on the way
            $this->registry->setAlias('bar', 'foo');
            $this->fail('Expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            // the alias keeps its old target
            $this->assertSame('baz', $this->registry->getAlias('bar'));
        }
    }

    public function testSetAliasReplacesWithoutCycle() : void
    {
        $this->registry->setAlias('foo', 'bar');
        $this->registry->setAlias('foo', 'baz');
        $this->assertSame('baz', $this->registry->getAlias('foo'));
    }

    public function testHasInstanceFollowsAlias() : void
    {
        $this->registry
            ->setInstance('bar', new FakeService(), ServiceLifetime::SCOPED);

        $this->registry->setAlias('foo', 'bar');
        $this->assertTrue($this->registry->hasInstance('foo'));
    }

    public function testGetInstanceFollowsAlias() : void
    {
        $service = new FakeService();
        $this->registry->setInstance('bar', $service, ServiceLifetime::SCOPED);
        $this->registry->setAlias('foo', 'bar');
        $this->assertSame($service, $this->registry->getInstance('foo'));
    }

    public function testSetInstanceFollowsAlias() : void
    {
        $service = new FakeService();
        $this->registry->setAlias('foo', 'bar');
        $this->registry->setInstance('foo', $service, ServiceLifetime::SCOPED);

        $this->registry->unsetAlias('foo');
        $this->assertSame($service, $this->registry->getInstance('bar'));
        $this->assertFalse($this->registry->hasInstance('foo'));
    }

    public function testUnsetInstanceFollowsAlias() : void
    {
        $this->registry
            ->setInstance('bar', new FakeService(), ServiceLifetime::SCOPED);

        $this->registry->setAlias('foo', 'bar');
        $this->registry->unsetInstance('foo');
        $this->assertFalse($this->registry->hasInstance('bar'));
    }

    public function testHasDefinitionFollowsAlias() : void
    {
        $this->registry->setDefinition(new Definition('bar'));
        $this->registry->setAlias('foo', 'bar');
        $this->assertTrue($this->registry->hasDefinition('foo'));
    }

    public function testGetDefinitionFollowsAlias() : void
    {
        $definition = new Definition('bar');
        $this->registry->setDefinition($definition);
        $this->registry->setAlias('foo', 'bar');

        $this->assertSame($definition, $this->registry->getDefinition('foo'));
    }

    public function testDefinitionFollowsAlias() : void
    {
        $this->registry->setAlias('foo', 'bar');
        $definition = $this->registry->definition('foo');

        $this->assertSame('bar', $definition->getServiceName());
        $this->assertSame($definition, $this->registry->getDefinition('bar'));
    }

    public function testNewDefinitionFollowsAlias() : void
    {
        $this->registry->setAlias('foo', 'bar');

        $this->assertSame(
            'bar',
            $this->registry->newDefinition('foo')->getServiceName(),
        );
    }

    public function testSetDefinitionRefusesAnAliasedServiceName() : void
    {
        $definition = new Definition('bar');
        $this->registry->setDefinition($definition);
        $this->registry->setAlias('foo', 'bar');

        try {
            $this->registry->setDefinition(new Definition('foo'));
            $this->fail('Expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            $this->assertSame($definition, $this->registry->getDefinition('bar'));
        }
    }

    public function testSetDefinitionAcceptsANewDefinitionMadeThroughAnAlias() : void
    {
        $this->registry->setAlias('foo', 'bar');
        $definition = $this->registry->newDefinition('foo');
        $this->registry->setDefinition($definition);
        $this->assertSame($definition, $this->registry->getDefinition('bar'));

        $this->registry->unsetAlias('foo');
        $this->assertFalse($this->registry->hasDefinition('foo'));
    }

    public function testUnsetDefinitionFollowsAlias() : void
    {
        $this->registry->setDefinition(new Definition('bar'));
        $this->registry->setAlias('foo', 'bar');
        $this->registry->unsetDefinition('foo');
        $this->assertFalse($this->registry->hasDefinition('bar'));
    }

    public function testSetAliasUnsetsTheInstanceAndDefinitionUnderTheName() : void
    {
        $singleton = new FakeService();

        $this->registry
            ->setInstance('a', new FakeService(), ServiceLifetime::SCOPED);

        $this->registry->setDefinition(new Definition('a'));
        $this->registry->setInstance('b', $singleton, ServiceLifetime::SINGLETON);
        $this->registry->setAlias('a', 'b');

        $this->registry->unsetAlias('a');
        $this->assertFalse($this->registry->hasInstance('a'));
        $this->assertFalse($this->registry->hasDefinition('a'));
        $this->assertSame($singleton, $this->registry->getInstance('b'));

        // the lifetime went with it, so a new lifetime does not conflict
        $this->registry
            ->setInstance('a', new FakeService(), ServiceLifetime::SINGLETON);

        $this->assertTrue($this->registry->hasInstance('a'));
    }

    public function testSetAliasRefusedLeavesTheEntriesUnderTheName() : void
    {
        $service = new FakeService();
        $definition = new Definition('p');
        $this->registry->setInstance('p', $service, ServiceLifetime::SCOPED);
        $this->registry->setDefinition($definition);
        $this->registry->setAlias('q', 'p');

        try {
            $this->registry->setAlias('p', 'q');
            $this->fail('Expected a ServiceThrowable');
        } catch (ServiceThrowable $e) {
            $this->assertSame($service, $this->registry->getInstance('p'));
            $this->assertSame($definition, $this->registry->getDefinition('p'));
        }
    }

    public function testSetAliasAgainLeavesTheOldTargetsEntries() : void
    {
        $service = new FakeService();
        $definition = new Definition('b');
        $this->registry->setInstance('b', $service, ServiceLifetime::SINGLETON);
        $this->registry->setDefinition($definition);
        $this->registry->setAlias('a', 'b');
        $this->registry->setAlias('a', 'c');

        $this->assertSame($service, $this->registry->getInstance('b'));
        $this->assertSame($definition, $this->registry->getDefinition('b'));
    }

    public function testSetAliasLeavesTheNewTargetsEntries() : void
    {
        $service = new FakeService();
        $definition = new Definition('c');
        $this->registry->setInstance('c', $service, ServiceLifetime::SINGLETON);
        $this->registry->setDefinition($definition);
        $this->registry->setAlias('a', 'c');

        $this->assertSame($service, $this->registry->getInstance('a'));
        $this->assertSame($definition, $this->registry->getDefinition('a'));
    }

    public function testNumericServiceNames() : void
    {
        $service = new FakeService();
        $this->registry->setInstance('123', $service, ServiceLifetime::SCOPED);
        $this->assertTrue($this->registry->hasInstance('123'));
        $this->assertSame($service, $this->registry->getInstance('123'));

        $this->registry->setAlias('456', '123');
        $this->assertSame('123', $this->registry->getAlias('456'));

        $this->registry->setAlias('789', '456');
        $this->assertSame('123', $this->registry->getAlias('789'));

        $this->assertSame(
            '123',
            $this->registry->definition('123')->getServiceName(),
        );

        $this->registry->unsetInstances(ServiceLifetime::SCOPED);
        $this->assertFalse($this->registry->hasInstance('123'));
    }
}
