<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Process;

use Phel\Mcp\Domain\Process\PhelProcessRunnerInterface;
use Phel\Mcp\Domain\Process\ProcessOutcome;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Shared\Performance\OpcacheReexec;
use RuntimeException;

use function bin2hex;
use function chmod;
use function fclose;
use function fopen;
use function fseek;
use function fstat;
use function function_exists;
use function getcwd;
use function getenv;
use function hrtime;
use function is_resource;
use function max;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function sprintf;
use function stream_get_contents;
use function sys_get_temp_dir;
use function unlink;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const SEEK_SET;

/**
 * Runs `php <phel> <arguments>` in the working directory.
 *
 * - stdin is a pipe closed at once, so a child that reads stdin sees the end
 *   of input instead of stealing the protocol stream it would inherit.
 * - stdout and stderr go to temporary files (mode 0600), never pipes: a
 *   chatty child cannot block on a full pipe.
 * - The deadline is a poll loop and `proc_terminate()`, never pcntl, so it
 *   works on Windows. A child that ignores SIGTERM gets SIGKILL.
 * - The child also carries `max_execution_time`, a few seconds past the
 *   deadline, as a backstop when the server dies without stopping it
 *   (SIGKILL, or any signal without ext-pcntl, as on Windows). Linux counts
 *   CPU time there, so a child that sleeps or waits on I/O outlives a killed
 *   server; macOS (measured on arm64) and Windows count wall time.
 *   `bin/phel` keeps user `-d` flags across its OPcache re-exec when it can
 *   read its own command line; the MCP worker also sets the limit itself
 *   from its request file.
 * - The child leads a process group of its own (ext-posix), killed when the
 *   child ends or is stopped. So a client that kills the server's group no
 *   longer reaches the child: it ends at its own time limit, and what it
 *   started may stay (PHP cannot ask the kernel to signal a child when its
 *   parent dies).
 * - The child runs without the OPcache re-exec breadcrumb, so it re-execs
 *   with the file cache of its own, as a standalone `phel` call would.
 *
 * @internal
 */
final readonly class PhelChildProcessRunner implements PhelProcessRunnerInterface
{
    /** Read by `bin/phel`, which then starts a process group of its own. */
    public const string PROCESS_GROUP_ENV = 'PHEL_MCP_PROCESS_GROUP';

    private const int POLL_MICROSECONDS = 20_000;

    private const int GRACE_MICROSECONDS = 300_000;

    /** What is read back of each stream; the rest of a runaway log is dropped. */
    private const int MAX_CAPTURE_BYTES = 16 * 1024 * 1024;

    private const int SIGTERM = 15;

    private const int SIGKILL = 9;

    /** How long past the deadline the child's own time limit fires. */
    private const int SELF_LIMIT_GRACE_SECONDS = 5;

    public function __construct(
        private string $phpBinary,
        private string $phelBinary,
    ) {}

    public function run(array $arguments, int $timeoutSeconds, CancellationToken $cancellation): ProcessOutcome
    {
        [$stdoutPath, $stdout] = $this->captureFile('phel-mcp-out-');
        [$stderrPath, $stderr] = $this->captureFile('phel-mcp-err-');
        if ($stdout === false || $stderr === false) {
            foreach ([[$stdoutPath, $stdout], [$stderrPath, $stderr]] as [$path, $handle]) {
                if ($handle !== false) {
                    fclose($handle);
                    @unlink($path);
                }
            }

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
            @unlink($stdoutPath);
            @unlink($stderrPath);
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
                $this->killGroup($status['pid']);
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
     * Stops the child and what it started: `bin/phel` puts an MCP child in a
     * process group of its own (ext-posix), so a `(php/shell_exec "sleep 99")`
     * goes with it. Without ext-posix only the child itself is signalled.
     *
     * @param resource $process
     */
    private function stop($process): void
    {
        $pid = proc_get_status($process)['pid'];
        $this->signal($process, $pid, self::SIGTERM);
        $graceEnd = hrtime(true) + self::GRACE_MICROSECONDS * 1_000;
        while (proc_get_status($process)['running'] && hrtime(true) < $graceEnd) {
            usleep(self::POLL_MICROSECONDS);
        }

        // SIGKILL whatever is left of the group, even after the child ended.
        $this->signal($process, $pid, self::SIGKILL);
        proc_close($process);
    }

    /**
     * The name is built here rather than by `tempnam`, which keeps only three
     * prefix characters on Windows, so `StaleTempFiles` can find it there too.
     * Mode 0600 is set before the child writes to it.
     *
     * @return array{string, false|resource}
     */
    private function captureFile(string $prefix): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
        $handle = @fopen($path, 'x+');
        if ($handle !== false) {
            @chmod($path, 0o600);
        }

        return [$path, $handle];
    }

    /**
     * A child is one-shot: what it left running in its group
     * (`(php/exec "sleep 99 > /dev/null &")`) ends with it. The child is
     * already reaped here, so if it left nothing in its group a process that
     * reused its pid within these microseconds and leads a group of its own
     * would be signalled; there is no pidfd in PHP to rule that out.
     */
    private function killGroup(int $pid): void
    {
        if (function_exists('posix_kill')) {
            @posix_kill(-$pid, self::SIGKILL);
        }
    }

    /**
     * @param resource $process
     */
    private function signal($process, int $pid, int $signal): void
    {
        if (function_exists('posix_kill') && @posix_kill(-$pid, $signal)) {
            return;
        }

        if (proc_get_status($process)['running']) {
            proc_terminate($process, $signal);
        }
    }

    /**
     * @return array<string, string>
     */
    private function childEnvironment(): array
    {
        $env = getenv();
        unset($env[OpcacheReexec::REEXEC_DONE_ENV], $env['PHEL_MCP_PROJECT_DIR_APPLIED']);
        $env[self::PROCESS_GROUP_ENV] = '1';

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
