<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

class FakeBadClassConstantConstructorService
{
    /** @phpstan-ignore classConstant.notFound (intentionally undefined) */
    public mixed $value = self::NO_SUCH_CONSTANT;

    public function __construct()
    {
    }
}
