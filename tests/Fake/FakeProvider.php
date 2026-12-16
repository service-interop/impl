<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use Closure;
use ServiceInterop\Interface\ServiceProvider;
use ServiceInterop\Interface\ServiceRegistry;

class FakeProvider implements ServiceProvider
{
    public int $calls = 0;

    /**
     * @param Closure(ServiceRegistry):void $register
     */
    public function __construct(protected Closure $register)
    {
    }

    public function registerServices(ServiceRegistry $services) : void
    {
        $this->calls ++;
        ($this->register)($services);
    }
}
