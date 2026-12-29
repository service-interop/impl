<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

class FakeAutoloadingDefaultService
{
    /** @phpstan-ignore class.notFound (intentionally missing, so autoloading it fails) */
    public mixed $value = FakeNoSuchDefaultClass::VALUE;
}
