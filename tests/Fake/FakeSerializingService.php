<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use ServiceInterop\Impl\Container;

class FakeSerializingService
{
    public static Container $container;

    public static ?string $serialized = null;

    public function __construct()
    {
        self::$serialized = serialize(self::$container);
    }
}
