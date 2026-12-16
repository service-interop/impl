<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use IocInterop\Interface\IocContainer;
use LogicException;

class FakeContainer implements IocContainer
{
    public function hasService(string $serviceName) : bool
    {
        return false;
    }

    public function getService(string $serviceName) : object
    {
        throw new LogicException("FakeContainer has no services");
    }
}
