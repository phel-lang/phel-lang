<?php

declare(strict_types=1);

namespace PhelTest\Unit\Support;

use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function hrtime;
use function posix_kill;
use function preg_match;
use function str_repeat;
use function usleep;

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

    public function test_it_feeds_stdin_larger_than_a_pipe_holds(): void
    {
        $result = Subprocess::run([PHP_BINARY, '-r', 'echo strlen(stream_get_contents(STDIN));'], stdin: str_repeat('x', 1_048_576));

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('1048576', $result->stdout);
    }

    public function test_a_shell_command_string_still_runs(): void
    {
        $result = Subprocess::run('echo one && echo two >&2 && exit 4');

        self::assertSame(4, $result->exitCode);
        self::assertSame("one\n", $result->stdout);
        self::assertSame("two\n", $result->stderr);
    }

    #[RequiresPhpExtension('posix')]
    public function test_a_hung_child_is_killed_at_the_limit_and_fails_with_its_command_and_output(): void
    {
        $message = $this->timeoutMessage([PHP_BINARY, '-r', 'echo getmypid(), "\n"; fwrite(STDERR, "waiting\n"); sleep(600);']);

        self::assertStringContainsString('Timed out after 5s running: ' . PHP_BINARY . ' -r', $message);
        self::assertStringContainsString("--- stderr ---\nwaiting\n", $message);
        self::assertSame(1, preg_match('/--- stdout ---\n(\d+)\n/', $message, $matches), $message);
        $this->assertProcessEnds((int) $matches[1], 'the hung child');
    }

    #[RequiresPhpExtension('posix')]
    #[RequiresPhpExtension('pcntl')]
    public function test_what_the_hung_child_started_is_killed_too(): void
    {
        $message = $this->timeoutMessage([
            PHP_BINARY,
            '-r',
            '$worker = proc_open([PHP_BINARY, "-r", "sleep(600);"], [], $pipes); echo proc_get_status($worker)["pid"], "\n"; sleep(600);',
        ]);

        self::assertSame(1, preg_match('/--- stdout ---\n(\d+)\n/', $message, $matches), $message);
        $this->assertProcessEnds((int) $matches[1], 'the worker the hung child started');
    }

    public function test_the_limit_covers_a_child_that_does_not_read_its_stdin(): void
    {
        $message = $this->timeoutMessage([PHP_BINARY, '-r', 'sleep(600); stream_get_contents(STDIN);'], str_repeat('x', 1_048_576));

        self::assertStringContainsString('Timed out after 5s', $message);
    }

    public function test_the_limit_covers_a_child_that_closes_its_output_and_keeps_running(): void
    {
        $message = $this->timeoutMessage([PHP_BINARY, '-r', 'fclose(STDOUT); fclose(STDERR); sleep(600);']);

        self::assertStringContainsString('Timed out after 5s', $message);
    }

    /**
     * @param list<string> $command
     */
    private function timeoutMessage(array $command, ?string $stdin = null): string
    {
        $startedAt = hrtime(true);
        try {
            Subprocess::run($command, stdin: $stdin, timeoutSeconds: 5.0);
        } catch (RuntimeException $runtimeException) {
            self::assertLessThan(30, (hrtime(true) - $startedAt) / 1e9, 'the run must stop at its limit, not when the child ends');

            return $runtimeException->getMessage();
        }

        self::fail('a hung child must not return');
    }

    private function assertProcessEnds(int $pid, string $what): void
    {
        // A killed process whose parent died stays a zombie until init reaps it.
        for ($attempt = 0; $attempt < 100 && posix_kill($pid, 0); ++$attempt) {
            usleep(50_000);
        }

        self::assertFalse(posix_kill($pid, 0), $what . ' is still running');
    }
}
