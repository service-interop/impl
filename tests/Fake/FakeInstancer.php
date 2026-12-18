<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use LogicException;
use Throwable;

class FakeInstancer
{
    public function newInstance() : Throwable
    {
        return new LogicException('created in a method named newInstance');
    }
}
