<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

abstract class FakeAbstractConstructorService
{
    public function __construct(public string $name = 'default')
    {
    }
}
