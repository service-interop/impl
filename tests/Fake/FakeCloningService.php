<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use ServiceInterop\Impl\Container;

class FakeCloningService
{
    public static Container $container;

    public static ?Container $clone = null;

    public function __construct()
    {
        self::$clone = clone self::$container;
    }
}
