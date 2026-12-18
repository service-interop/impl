<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use Generator;
use ReflectionClass;

class FakeNestedRefusalService
{
    public function __construct()
    {
        (new ReflectionClass(Generator::class))->newInstance();
    }
}
