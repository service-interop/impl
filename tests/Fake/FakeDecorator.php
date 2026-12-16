<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

class FakeDecorator
{
    public function __construct(public object $inner)
    {
    }
}
