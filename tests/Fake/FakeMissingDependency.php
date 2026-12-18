<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use IocInterop\Interface\IocThrowable;
use RuntimeException;

class FakeMissingDependency extends RuntimeException implements IocThrowable
{
}
