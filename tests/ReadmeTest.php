<?php
declare(strict_types=1);

namespace ServiceInterop\Impl;

use ReflectionProperty;

class ReadmeTest extends \PHPUnit\Framework\TestCase
{
    public function testExamplesParse() : void
    {
        $examples = $this->examples();
        $this->assertNotEmpty($examples);

        foreach ($examples as $example) {
            // throws a ParseError on a syntax error
            $this->assertNotEmpty(token_get_all("<?php\n" . $example, TOKEN_PARSE));
        }
    }

    public function testExamplesRun() : void
    {
        if (! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is not loaded.');
        }

        // the classes the examples assume
        eval(
            <<<'PHP'
            class Logger
            {
                public string $level = 'info';
            }

            class UserRepository
            {
                public function __construct(public PDO $pdo)
                {
                }
            }
            PHP
        );

        $code = implode("\n", $this->examples())
            . "\nreturn [\$containerFactory, \$ioc, \$users, \$logger, \$checkingFactory];";

        $result = eval($code);

        $this->assertIsArray($result);
        [$containerFactory, $ioc, $users, $logger, $checkingFactory] = $result;

        $this->assertInstanceOf(ContainerFactory::class, $containerFactory);
        $this->assertInstanceOf(Container::class, $ioc);
        $this->assertIsObject($users);
        $this->assertSame('UserRepository', $users::class);
        $this->assertIsObject($logger);
        $this->assertSame('Logger', $logger::class);

        $level = (new ReflectionProperty($logger, 'level'))->getValue($logger);
        $this->assertSame('debug', $level);

        // SCOPED within one container, SINGLETON across containers
        $this->assertSame($users, $ioc->getService('UserRepository'));
        $nextUsers = $containerFactory->newContainer()->getService('users');
        $this->assertNotSame($users, $nextUsers);

        $this->assertSame(
            (new ReflectionProperty($users, 'pdo'))->getValue($users),
            (new ReflectionProperty($nextUsers, 'pdo'))->getValue($nextUsers),
        );

        // the example's services pass the lifetime check
        $this->assertInstanceOf(
            LifetimeCheckingContainerFactory::class,
            $checkingFactory,
        );

        $checking = $checkingFactory->newContainer();
        $this->assertSame('UserRepository', $checking->getService('users')::class);
        $this->assertSame('Logger', $checking->getService('Logger')::class);
    }

    public function testProseMethodsExist() : void
    {
        $readme = (string) file_get_contents(
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'README.md',
        );

        $prose = (string) preg_replace('/```.*?```/s', '', $readme);
        preg_match_all('/\$this->(\w+)\(/', $prose, $matches);
        $this->assertNotEmpty($matches[1]);

        foreach ($matches[1] as $name) {
            $this->assertTrue(
                method_exists(Services::class, $name)
                    || method_exists(Definition::class, $name),
                "README prose calls \$this->{$name}(), which does not exist",
            );
        }
    }

    /**
     * @return string[]
     */
    protected function examples() : array
    {
        $readme = (string) file_get_contents(
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'README.md',
        );

        preg_match_all('/```php\n(.*?)```/s', $readme, $matches);

        return $matches[1];
    }
}
