<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use RuntimeException;

class FakeThrowingService
{
    public function __construct()
    {
        throw new RuntimeException('constructor failed');
    }
}
