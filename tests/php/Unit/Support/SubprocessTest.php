<?php

declare(strict_types=1);

namespace PhelTest\Unit\Support;

use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function microtime;
use function posix_kill;
use function preg_match;

use const PHP_BINARY;

final class SubprocessTest extends TestCase
{
    public function test_it_returns_the_exit_code_and_both_streams(): void
    {
        $result = Subprocess::run([PHP_BINARY, '-r', 'echo "out"; fwrite(STDERR, "err"); exit(3);']);

        self::assertSame(3, $result->exitCode);
        self::assertSame('out', $result->stdout);
        self::assertSame('err', $result->stderr);
    }

    #[RequiresPhpExtension('posix')]
    public function test_a_hung_child_is_killed_at_the_limit_and_fails_with_its_command_and_output(): void
    {
        $message = '';
        $startedAt = microtime(true);
        try {
            Subprocess::run(
                [PHP_BINARY, '-r', 'echo getmypid(), "\n"; fwrite(STDERR, "waiting\n"); sleep(600);'],
                timeoutSeconds: 1.0,
            );
            self::fail('a hung child must not return');
        } catch (RuntimeException $runtimeException) {
            $message = $runtimeException->getMessage();
        }

        self::assertLessThan(300, microtime(true) - $startedAt, 'the run must stop at its limit, not when the child ends');
        self::assertStringContainsString('Timed out after 1s running: ' . PHP_BINARY . ' -r', $message);
        self::assertStringContainsString("--- stderr ---\nwaiting\n", $message);
        self::assertSame(1, preg_match('/--- stdout ---\n(\d+)\n/', $message, $matches), $message);
        self::assertFalse(posix_kill((int) $matches[1], 0), 'the hung child is still running');
    }
}
