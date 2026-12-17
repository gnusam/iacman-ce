<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * tests/bootstrap.php must refuse to start on any database that is not a test one, because
 * RefreshDatabase runs migrate:fresh. The guard runs in a child process and only reads an
 * environment variable: no connection is ever opened, so the development data is not at risk.
 */
class TestDatabaseGuardTest extends TestCase
{
    /** @return array{int, string} exit code and stderr of the bootstrap. */
    private function runBootstrap(string $database): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__).'/bootstrap.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            // A clean environment: only the variable under test.
            ['DB_DATABASE' => $database, 'PATH' => (string) getenv('PATH')],
        );

        $this->assertIsResource($process);

        stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $error];
    }

    /** @return array<string, array{string}> */
    public static function refusedDatabases(): array
    {
        return [
            'the development database' => ['iacman'],
            'a name that merely contains test' => ['iacman_test_backup'],
            'a production-looking name' => ['iacman_prod'],
            'an empty name' => [''],
        ];
    }

    #[DataProvider('refusedDatabases')]
    public function test_a_database_that_is_not_a_test_one_is_refused(string $database): void
    {
        [$code, $error] = $this->runBootstrap($database);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Refusing to run the tests', $error);
        $this->assertStringContainsString("\"{$database}\"", $error);
    }

    public function test_the_test_database_is_accepted(): void
    {
        [$code, $error] = $this->runBootstrap('iacman_test');

        $this->assertSame(0, $code, $error);
        $this->assertSame('', $error);
    }
}
