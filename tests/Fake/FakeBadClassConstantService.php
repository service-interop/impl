<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

class FakeBadClassConstantService
{
    /** @phpstan-ignore classConstant.notFound (intentionally undefined) */
    public mixed $value = self::NO_SUCH_CONSTANT;
}
