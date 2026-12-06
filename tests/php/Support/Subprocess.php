<?php

declare(strict_types=1);

namespace PhelTest\Support;

use RuntimeException;

use function array_values;
use function fclose;
use function feof;
use function fread;
use function function_exists;
use function fwrite;
use function hrtime;
use function implode;
use function intdiv;
use function is_array;
use function is_resource;
use function posix_kill;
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

use const PHP_BINARY;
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

    /** Puts the child in a process group of its own, so a timeout can stop what it started too. */
    private const string GROUP_LEADER = 'posix_setpgid(0, 0); pcntl_exec("/bin/sh", ["-c", "exec \"\$@\"", "sh", ...array_slice($argv, 1)]);';

    private function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
    ) {}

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

        $ownGroup = self::canLeadAGroup();
        $launched = $ownGroup ? [PHP_BINARY, '-r', self::GROUP_LEADER, '--', ...(is_array($command) ? $command : ['/bin/sh', '-c', $command])] : $command;
        $process = proc_open($launched, $descriptors, $pipes, $cwd, $env);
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

            if ($open === []) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitStatus = $status;
                    break;
                }

                usleep(10_000);

                continue;
            }

            $read = array_values($open);
            $write = is_resource($stdinPipe) && $pending !== '' ? [$stdinPipe] : null;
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

            self::kill($process, $ownGroup);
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

    private static function canLeadAGroup(): bool
    {
        return PHP_OS_FAMILY !== 'Windows' && function_exists('posix_setpgid') && function_exists('pcntl_exec');
    }

    /**
     * @param resource $process
     */
    private static function kill($process, bool $ownGroup): void
    {
        $pid = proc_get_status($process)['pid'];
        if ($ownGroup) {
            posix_kill(-$pid, self::SIGKILL);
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
