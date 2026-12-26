<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use IocInterop\Interface\IocContainer;
use IocInterop\Interface\IocThrowable;

class FakeCaptiveFactories
{
    public static ?string $serialized = null;

    public static function user(IocContainer $ioc) : object
    {
        return new FakeService();
    }

    // catches the captive error, then serializes the container mid-build
    public static function mailer(IocContainer $ioc) : object
    {
        try {
            $ioc->getService('user');
        } catch (IocThrowable) {
        }

        self::$serialized = serialize($ioc);
        return new FakeService();
    }
}
