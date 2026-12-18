<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use Generator;
use ServiceInterop\Impl\Definition;
use ServiceInterop\Impl\ServiceException;

class FakeRethrownRefusalService
{
    public function __construct()
    {
        try {
            (new Definition(Generator::class))->buildInstance(new FakeContainer());
        } catch (ServiceException $e) {
            throw $e->getPrevious() ?? $e;
        }
    }
}
