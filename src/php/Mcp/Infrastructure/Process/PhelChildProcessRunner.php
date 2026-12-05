<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Process;

use Phel\Mcp\Domain\Process\PhelProcessRunnerInterface;
use Phel\Mcp\Domain\Process\ProcessOutcome;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Shared\Performance\OpcacheReexec;
use RuntimeException;

use function fclose;
use function fseek;
use function fstat;
use function getcwd;
use function getenv;
use function hrtime;
use function is_resource;
use function max;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function sprintf;
use function stream_get_contents;
use function tmpfile;
use function usleep;

use const SEEK_SET;

/**
 * Runs `php <phel> <arguments>` in the working directory.
 *
 * - stdin is a pipe closed at once, so a child that reads stdin sees the end
 *   of input instead of stealing the protocol stream it would inherit.
 * - stdout and stderr go to temporary files, never pipes: a chatty child
 *   cannot block on a full pipe.
 * - The deadline is a poll loop and `proc_terminate()`, never pcntl, so it
 *   works on Windows. A child that ignores SIGTERM gets SIGKILL.
 * - The child also carries `max_execution_time`, a few seconds past the
 *   deadline, as a backstop when the server dies without stopping it
 *   (SIGKILL, or any signal without ext-pcntl, as on Windows). It counts
 *   CPU time on Linux and macOS, so a child that sleeps or waits on I/O
 *   outlives a killed server. `bin/phel` keeps user `-d` flags across its
 *   OPcache re-exec when it can read its own command line; the MCP worker
 *   also sets the limit itself from its request file.
 * - The child runs without the OPcache re-exec breadcrumb, so it re-execs
 *   with the file cache of its own, as a standalone `phel` call would.
 *
 * @internal
 */
final readonly class PhelChildProcessRunner implements PhelProcessRunnerInterface
{
    private const int POLL_MICROSECONDS = 20_000;

    private const int GRACE_MICROSECONDS = 300_000;

    /** What is read back of each stream; the rest of a runaway log is dropped. */
    private const int MAX_CAPTURE_BYTES = 16 * 1024 * 1024;

    private const int SIGKILL = 9;

    /** How long past the deadline the child's own time limit fires. */
    private const int SELF_LIMIT_GRACE_SECONDS = 5;

    public function __construct(
        private string $phpBinary,
        private string $phelBinary,
    ) {}

    public function run(array $arguments, int $timeoutSeconds, CancellationToken $cancellation): ProcessOutcome
    {
        $stdout = tmpfile();
        $stderr = tmpfile();
        if ($stdout === false || $stderr === false) {
            throw new RuntimeException('Cannot create a temporary file for the child process output.');
        }

        try {
            $pipes = [];
            $cwd = getcwd();
            $process = @proc_open(
                [
                    $this->phpBinary,
                    '-d',
                    'max_execution_time=' . ($timeoutSeconds + self::SELF_LIMIT_GRACE_SECONDS),
                    $this->phelBinary,
                    ...$arguments,
                ],
                [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr],
                $pipes,
                $cwd === false ? null : $cwd,
                $this->childEnvironment(),
            );
            if (!is_resource($process)) {
                throw new RuntimeException(sprintf('Cannot start `%s %s`.', $this->phelBinary, $arguments[0] ?? ''));
            }

            fclose($pipes[0]);
            [$exitCode, $timedOut, $cancelled] = $this->wait($process, $timeoutSeconds, $cancellation);

            return new ProcessOutcome($exitCode, $this->contents($stdout), $this->contents($stderr), $timedOut, $cancelled);
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    /**
     * @param resource $process
     *
     * @return array{int, bool, bool} exit code, timed out, cancelled
     */
    private function wait($process, int $timeoutSeconds, CancellationToken $cancellation): array
    {
        $deadline = hrtime(true) + $timeoutSeconds * 1_000_000_000;

        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                proc_close($process);

                return [$status['exitcode'], false, false];
            }

            $timedOut = hrtime(true) >= $deadline;
            if ($timedOut || $cancellation->isCancelled()) {
                $this->stop($process);

                return [-1, $timedOut, !$timedOut];
            }

            usleep(self::POLL_MICROSECONDS);
        }
    }

    /**
     * @param resource $process
     */
    private function stop($process): void
    {
        proc_terminate($process);
        $graceEnd = hrtime(true) + self::GRACE_MICROSECONDS * 1_000;
        while (proc_get_status($process)['running'] && hrtime(true) < $graceEnd) {
            usleep(self::POLL_MICROSECONDS);
        }

        if (proc_get_status($process)['running']) {
            proc_terminate($process, self::SIGKILL);
        }

        proc_close($process);
    }

    /**
     * @return array<string, string>
     */
    private function childEnvironment(): array
    {
        $env = getenv();
        unset($env[OpcacheReexec::REEXEC_DONE_ENV]);

        return $env;
    }

    /**
     * @param resource $file
     */
    private function contents($file): string
    {
        $size = fstat($file)['size'] ?? 0;
        fseek($file, max(0, $size - self::MAX_CAPTURE_BYTES), SEEK_SET);

        return (string) stream_get_contents($file);
    }
}
