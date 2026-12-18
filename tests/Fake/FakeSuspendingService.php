<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use Fiber;

class FakeSuspendingService
{
    public function __construct()
    {
        Fiber::suspend();
    }
}
