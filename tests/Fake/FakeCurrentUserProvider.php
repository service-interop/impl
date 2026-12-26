<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use IocInterop\Interface\IocContainer;

class FakeCurrentUserProvider
{
    public function __construct(protected IocContainer $ioc)
    {
    }

    public function get() : object
    {
        return $this->ioc->getService('user');
    }
}
