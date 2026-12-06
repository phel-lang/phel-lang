<?php

declare(strict_types=1);

namespace PhelTest\Support;

use RuntimeException;

use function fclose;
use function feof;
use function fread;
use function fwrite;
use function implode;
use function is_array;
use function is_resource;
use function max;
use function microtime;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function sprintf;
use function stream_select;
use function stream_set_blocking;
use function substr_count;
use function usleep;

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
     * @param list<string>|string        $command              a list runs without a shell
     * @param string|null                $stdin                null inherits the parent's stdin
     * @param array<string, string>|null $env                  null inherits the parent's environment
     * @param int|null                   $closeStdinAfterLines keep stdin open until stdout holds this many lines,
     *                                                         for a server that treats closed stdin as shutdown
     * @param float                      $timeoutSeconds       past this the child is killed and the run fails, so a hung
     *                                                         child names its command instead of stalling the CI job
     */
    public static function run(
        array|string $command,
        ?string $cwd = null,
        ?string $stdin = null,
        ?array $env = null,
        ?int $closeStdinAfterLines = null,
        float $timeoutSeconds = 300.0,
    ): self {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        if ($stdin !== null) {
            $descriptors[0] = ['pipe', 'r'];
        }

        $process = proc_open($command, $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('proc_open failed for: ' . (is_array($command) ? implode(' ', $command) : $command));
        }

        $openStdin = null;
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
            if ($closeStdinAfterLines === null) {
                fclose($pipes[0]);
            } else {
                $openStdin = $pipes[0];
            }
        }

        [$stdout, $stderr, $timedOut] = self::drain($pipes[1], $pipes[2], $openStdin, $closeStdinAfterLines ?? 0, microtime(true) + $timeoutSeconds);

        if ($timedOut) {
            proc_terminate($process, self::SIGKILL);
            proc_close($process);

            throw new RuntimeException(sprintf(
                "Timed out after %ss running: %s\n--- stdout ---\n%s\n--- stderr ---\n%s",
                $timeoutSeconds,
                is_array($command) ? implode(' ', $command) : $command,
                $stdout,
                $stderr,
            ));
        }

        return new self(proc_close($process), $stdout, $stderr);
    }

    /**
     * @param resource      $stdoutPipe
     * @param resource      $stderrPipe
     * @param resource|null $openStdin  closed once stdout holds `$closeAfterLines` lines, or at its end
     *
     * @return array{string, string, bool} stdout, stderr and whether the deadline passed first
     */
    private static function drain($stdoutPipe, $stderrPipe, $openStdin, int $closeAfterLines, float $deadline): array
    {
        $open = [1 => $stdoutPipe, 2 => $stderrPipe];
        $output = [1 => '', 2 => ''];
        $timedOut = false;
        foreach ($open as $pipe) {
            stream_set_blocking($pipe, false);
        }

        while ($open !== []) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $timedOut = true;
                foreach ($open as $pipe) {
                    fclose($pipe);
                }

                break;
            }

            $read = $open;
            $write = null;
            $except = null;
            $seconds = (int) $remaining;
            if (stream_select($read, $write, $except, $seconds, max(0, (int) (($remaining - $seconds) * 1_000_000))) === false) {
                usleep(10_000);

                continue;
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

            if (is_resource($openStdin) && (substr_count($output[1], "\n") >= $closeAfterLines || !isset($open[1]))) {
                fclose($openStdin);
                $openStdin = null;
            }
        }

        if (is_resource($openStdin)) {
            fclose($openStdin);
        }

        return [$output[1], $output[2], $timedOut];
    }
}
