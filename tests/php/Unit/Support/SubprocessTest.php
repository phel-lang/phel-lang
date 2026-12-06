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
use function sprintf;
use function str_repeat;

use function usleep;

use const PHP_BINARY;
use const PHP_OS_FAMILY;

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
        $this->skipLargeStdinOnWindows();
        $result = Subprocess::run([PHP_BINARY, '-r', 'echo strlen(stream_get_contents(STDIN));'], stdin: str_repeat('x', 1_048_576));

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('1048576', $result->stdout);
    }

    public function test_a_shell_command_string_still_runs(): void
    {
        $isWindows = PHP_OS_FAMILY === 'Windows';
        $lineEnding = $isWindows ? "\r\n" : "\n";
        $command = $isWindows ? 'echo one&& echo two>&2&& exit 4' : 'echo one && echo two >&2 && exit 4';

        $result = Subprocess::run($command);

        self::assertSame(4, $result->exitCode);
        self::assertSame('one' . $lineEnding, $result->stdout);
        self::assertSame('two' . $lineEnding, $result->stderr);
    }

    #[RequiresPhpExtension('posix')]
    public function test_a_hung_child_is_killed_at_the_limit_and_fails_with_its_command_and_output(): void
    {
        $message = $this->timeoutMessage([PHP_BINARY, '-r', 'echo getmypid(), "\n"; fwrite(STDERR, "waiting\n"); sleep(600);']);

        self::assertStringContainsString('Timed out after 5s running: ' . PHP_BINARY . ' -r', $message);
        self::assertStringContainsString("--- stderr ---\nwaiting\n", $message);
        self::assertSame(1, preg_match('/--- stdout ---\n(\d+)\n/', $message, $matches), $message);
        self::assertFalse(posix_kill((int) $matches[1], 0), 'the hung child is still running');
    }

    #[RequiresPhpExtension('posix')]
    public function test_what_the_hung_child_started_is_killed_too(): void
    {
        $lock = (string) tempnam(sys_get_temp_dir(), 'phel-subprocess-lock-');
        $worker = sprintf('$f = fopen(%s, "c"); flock($f, LOCK_EX); echo "locked\n"; sleep(600);', var_export($lock, true));
        $message = $this->timeoutMessage([
            PHP_BINARY,
            '-r',
            sprintf('proc_open([PHP_BINARY, "-r", %s], [], $pipes); sleep(600);', var_export($worker, true)),
        ]);

        self::assertStringContainsString("--- stdout ---\nlocked\n", $message, 'the worker took its lock before the limit');
        $handle = fopen($lock, 'c');
        self::assertIsResource($handle);
        for ($attempt = 0; $attempt < 100 && !flock($handle, LOCK_EX | LOCK_NB); ++$attempt) {
            usleep(50_000);
        }

        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB), 'the worker the hung child started still holds its lock');
        fclose($handle);
        unlink($lock);
    }

    public function test_the_limit_covers_a_child_that_does_not_read_its_stdin(): void
    {
        $this->skipLargeStdinOnWindows();
        $message = $this->timeoutMessage([PHP_BINARY, '-r', 'sleep(600); stream_get_contents(STDIN);'], str_repeat('x', 1_048_576));

        self::assertStringContainsString('Timed out after 5s', $message);
    }

    public function test_the_limit_covers_a_child_that_closes_its_output_and_keeps_running(): void
    {
        $message = $this->timeoutMessage([PHP_BINARY, '-r', 'fclose(STDOUT); fclose(STDERR); sleep(600);']);

        self::assertStringContainsString('Timed out after 5s', $message);
    }

    public function test_stdin_is_still_written_after_the_child_closes_its_output(): void
    {
        $this->skipLargeStdinOnWindows();
        $marker = (string) tempnam(sys_get_temp_dir(), 'phel-subprocess-stdin-');
        $code = sprintf('fclose(STDOUT); fclose(STDERR); file_put_contents(%s, strlen(stream_get_contents(STDIN)));', var_export($marker, true));

        $result = Subprocess::run([PHP_BINARY, '-r', $code], stdin: str_repeat('x', 1_048_576), timeoutSeconds: 60.0);

        self::assertSame(0, $result->exitCode);
        self::assertSame('1048576', file_get_contents($marker));
        unlink($marker);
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

    private function skipLargeStdinOnWindows(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('A write to a full stdin pipe can block past the limit on Windows.');
        }
    }
}
