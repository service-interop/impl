<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

class FakeBadDefaultService
{
    /** @phpstan-ignore constant.notFound (intentionally undefined) */
    public mixed $value = NO_SUCH_CONSTANT;
}
