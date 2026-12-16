<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

class FakeOptionalArgService
{
    public function __construct(public string $name = 'default')
    {
    }
}
