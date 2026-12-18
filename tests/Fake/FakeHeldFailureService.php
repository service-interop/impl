<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use LogicException;
use Throwable;

class FakeHeldFailureService
{
    public static ?Throwable $failure = null;

    public function __construct()
    {
        throw self::$failure ?? new LogicException('no failure set');
    }
}
