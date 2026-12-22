<?php

declare(strict_types=1);

namespace PhelTest\Support;

use RuntimeException;

use function array_diff_key;
use function array_reverse;
use function array_shift;
use function array_values;
use function exec;
use function fclose;
use function feof;
use function fread;
use function function_exists;
use function fwrite;
use function getenv;
use function hrtime;
use function implode;
use function intdiv;
use function is_array;
use function is_resource;
use function posix_kill;
use function preg_match;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function sprintf;
use function stream_select;
use function stream_set_blocking;
use function substr;
use function substr_count;
use function usleep;

use const PHP_OS_FAMILY;

/**
 * Runs a child process and reads stdout and stderr together.
 *
 * Reading one pipe to the end before the other deadlocks as soon as the child
 * writes more than a pipe holds to the unread one (16 KB on macOS): the child
 * blocks on its write and never exits (#3378).
 */
final readonly class Subprocess
{
    private const int SIGKILL = 9;

    private function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
    ) {}

    /**
     * The environment of the tests without the variables that give all of them
     * one state directory. A process with it keeps its files in its project.
     *
     * @return array<string, string>
     */
    public static function ownStateEnvironment(): array
    {
        return array_diff_key(getenv(), ['PHEL_CACHE_DIR' => '', 'PHEL_DIR' => '', 'PHEL_TEST_SHARED_CACHE_DIR' => '']);
    }

    /**
     * @param list<string>|string        $command              a list runs without a shell
     * @param string|null                $stdin                null inherits the parent's stdin
     * @param array<string, string>|null $env                  null inherits the parent's environment
     * @param int|null                   $closeStdinAfterLines keep stdin open until stdout holds this many lines,
     *                                                         for a server that treats closed stdin as shutdown
     * @param float                      $timeoutSeconds       from launch to exit; past it the child and what it started are
     *                                                         killed and the run fails, naming its command and output
     */
    public static function run(
        array|string $command,
        ?string $cwd = null,
        ?string $stdin = null,
        ?array $env = null,
        ?int $closeStdinAfterLines = null,
        float $timeoutSeconds = 300.0,
    ): self {
        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1e9);
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        if ($stdin !== null) {
            $descriptors[0] = ['pipe', 'r'];
        }

        $process = proc_open($command, $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('proc_open failed for: ' . self::describe($command));
        }

        $output = [1 => '', 2 => ''];
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        foreach ($open as $pipe) {
            stream_set_blocking($pipe, false);
        }

        $stdinPipe = $pipes[0] ?? null;
        $pending = $stdin ?? '';
        if (is_resource($stdinPipe)) {
            stream_set_blocking($stdinPipe, false);
        }

        $exitStatus = null;
        while (true) {
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
                break;
            }

            if (is_resource($stdinPipe) && $pending === '' && ($closeStdinAfterLines === null || substr_count($output[1], "\n") >= $closeStdinAfterLines || !isset($open[1]))) {
                fclose($stdinPipe);
                $stdinPipe = null;
            }

            $writing = is_resource($stdinPipe) && $pending !== '';
            if ($open === [] && !$writing) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitStatus = $status;
                    break;
                }

                usleep(10_000);

                continue;
            }

            $read = array_values($open);
            $write = $writing ? [$stdinPipe] : null;
            $except = null;
            $microseconds = intdiv($remaining, 1000);
            if (stream_select($read, $write, $except, intdiv($microseconds, 1_000_000), $microseconds % 1_000_000) === false) {
                usleep(10_000);

                continue;
            }

            if ($write !== null && $write !== []) {
                $written = @fwrite($stdinPipe, $pending);
                $pending = $written === false ? '' : substr($pending, $written);
            }

            foreach ($open as $fd => $pipe) {
                $chunk = fread($pipe, 65_536);
                if ($chunk !== false) {
                    $output[$fd] .= $chunk;
                }

                if (feof($pipe)) {
                    fclose($pipe);
                    unset($open[$fd]);
                }
            }
        }

        if (is_resource($stdinPipe)) {
            fclose($stdinPipe);
        }

        if ($exitStatus === null) {
            foreach ($open as $pipe) {
                fclose($pipe);
            }

            self::killTree($process);
            proc_close($process);

            throw new RuntimeException(sprintf(
                "Timed out after %ss running: %s\n--- stdout ---\n%s\n--- stderr ---\n%s",
                $timeoutSeconds,
                self::describe($command),
                $output[1],
                $output[2],
            ));
        }

        $exitCode = proc_close($process);
        if ($exitStatus['signaled']) {
            $exitCode = $exitStatus['termsig'];
        } elseif ($exitCode === -1) {
            $exitCode = $exitStatus['exitcode'];
        }

        return new self($exitCode, $output[1], $output[2]);
    }

    /**
     * Kills the child's descendants, deepest first, then the child: a test runner's Ctrl-C still
     * reaches them all because they stay in its process group. Windows only stops the direct child.
     *
     * @param resource $process
     */
    private static function killTree($process): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && function_exists('posix_kill')) {
            $children = [];
            exec('ps -A -o pid= -o ppid=', $rows);
            foreach ($rows as $row) {
                if (preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $row, $match) === 1) {
                    $children[(int) $match[2]][] = (int) $match[1];
                }
            }

            $descendants = [];
            $queue = [proc_get_status($process)['pid']];
            while ($queue !== []) {
                foreach ($children[array_shift($queue)] ?? [] as $child) {
                    $descendants[] = $child;
                    $queue[] = $child;
                }
            }

            foreach (array_reverse($descendants) as $pid) {
                posix_kill($pid, self::SIGKILL);
            }
        }

        proc_terminate($process, self::SIGKILL);
    }

    /**
     * @param list<string>|string $command
     */
    private static function describe(array|string $command): string
    {
        return is_array($command) ? implode(' ', $command) : $command;
    }
}
