<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

class FakeBadDefaultConstructorService
{
    /** @phpstan-ignore constant.notFound (intentionally undefined) */
    public mixed $value = NO_SUCH_CONSTANT;

    public function __construct()
    {
    }
}
