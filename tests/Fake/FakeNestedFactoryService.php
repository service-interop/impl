<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use ReflectionClass;
use ServiceInterop\Impl\Definition;

class FakeNestedFactoryService
{
    public function __construct()
    {
        // newInstance() refuses the container argument for a class with no constructor
        (new Definition('nested'))
            ->setFactory([new ReflectionClass(FakeService::class), 'newInstance'])
            ->buildInstance(new FakeContainer());
    }
}
