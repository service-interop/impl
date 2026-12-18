<?php
declare(strict_types=1);

namespace ServiceInterop\Impl\Fake;

use Odbc\Connection;

class FakeOdbcConstructorService extends Connection
{
    public function __construct()
    {
    }
}
