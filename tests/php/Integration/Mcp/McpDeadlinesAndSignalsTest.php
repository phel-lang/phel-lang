<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mcp;

use function array_column;
use function bin2hex;
use function fclose;
use function fgets;
use function file_get_contents;
use function function_exists;
use function fwrite;
use function hrtime;
use function json_encode;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function sprintf;
use function stream_set_timeout;
use function sys_get_temp_dir;
use function trim;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PHP_BINARY;
use const PHP_OS_FAMILY;

/**
 * `phel mcp` stops its children at a deadline, on cancellation, on closed
 * stdin and on a signal, and what they started goes with them (ADR 0024).
 */
final class McpDeadlinesAndSignalsTest extends AbstractMcpCommandTestCase
{
    public function test_eval_stops_at_the_deadline_and_the_server_keeps_answering(): void
    {
        $pidFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phel-mcp-pid-' . bin2hex(random_bytes(6));
        $this->cleanup[] = $pidFile;
        $code = sprintf('(php/file_put_contents %s (php/getmypid)) (println "hi") (loop [] (recur))', json_encode($pidFile, JSON_UNESCAPED_SLASHES));

        // The deadline also covers booting the child: on a slow runner 2
        // seconds ended before the `println`, even with a warm cache.
        $this->mcp([$this->call(1, 'eval', ['code' => '(+ 1 2)'])]);
        $start = hrtime(true);
        $run = $this->mcp([
            $this->call(1, 'eval', ['code' => $code, 'timeoutSeconds' => 10]),
            $this->request(2, 'tools/list'),
        ]);
        $seconds = (hrtime(true) - $start) / 1e9;

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        $timedOut = $run['lines'][0]['result'];
        self::assertTrue($timedOut['isError']);
        self::assertTrue($timedOut['structuredContent']['timedOut']);
        self::assertStringContainsString('timed out after 10 seconds', (string) $timedOut['structuredContent']['error']);
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame('hi', $timedOut['structuredContent']['output'], 'what it printed before the deadline (ext-pcntl)');
        }

        self::assertSame(self::TOOLS, array_column($run['lines'][1]['result']['tools'], 'name'));
        self::assertLessThan(40.0, $seconds, 'the deadline should stop the loop after about 10 seconds');
        $this->assertProcessGone(trim((string) @file_get_contents($pidFile)));
    }

    public function test_a_cancelled_eval_is_stopped_and_gets_no_reply(): void
    {
        $start = hrtime(true);
        $run = $this->mcp([
            $this->call(1, 'eval', ['code' => '(loop [] (recur))', 'timeoutSeconds' => 60]),
            ['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 1, 'reason' => 'test']],
            $this->request(2, 'tools/list'),
        ], null, 1);
        $seconds = (hrtime(true) - $start) / 1e9;

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame([2], array_column($run['lines'], 'id'));
        self::assertLessThan(30.0, $seconds, 'the cancellation should stop the child long before its deadline');
    }

    public function test_closing_stdin_stops_a_running_child_after_the_grace_and_the_server_exits(): void
    {
        $start = hrtime(true);
        $run = $this->mcp([$this->call(1, 'eval', ['code' => '(php/sleep 60)', 'timeoutSeconds' => 120])], null, false);
        $seconds = (hrtime(true) - $start) / 1e9;

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertTrue($run['lines'][0]['result']['isError']);
        self::assertStringContainsString('stopped before it finished', (string) $run['lines'][0]['result']['structuredContent']['error']);
        self::assertLessThan(40.0, $seconds, 'closed stdin leaves the requests one 15 second grace, not the 120 second deadline');
    }

    public function test_a_termination_signal_stops_an_idle_server(): void
    {
        if (!function_exists('pcntl_signal') || PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Signal handling needs ext-pcntl.');
        }

        $process = proc_open(
            [PHP_BINARY, $this->repoRoot() . '/bin/phel', 'mcp'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $this->repoRoot(),
        );
        self::assertIsResource($process);

        // A reply means the handlers are installed. stdin stays
        // open, so only the signal can end the server.
        fwrite($pipes[0], json_encode($this->request(1, 'tools/list'), JSON_THROW_ON_ERROR) . "\n");
        stream_set_timeout($pipes[1], 60);
        self::assertStringContainsString('"id":1', (string) fgets($pipes[1]));
        proc_terminate($process, 15);
        $start = hrtime(true);
        while (proc_get_status($process)['running'] && (hrtime(true) - $start) / 1e9 < 60) {
            usleep(50_000);
        }

        $status = proc_get_status($process);
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($process);

        self::assertFalse($status['running'], 'the server still runs 60 seconds after SIGTERM');
        self::assertSame(143, $status['exitcode'], '128 + SIGTERM');
    }

    public function test_what_a_finished_eval_left_running_is_stopped(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_kill')) {
            self::markTestSkipped('Process groups need ext-posix.');
        }

        $run = $this->mcp([$this->call(1, 'eval', ['code' => '(php/exec "sleep 33 > /dev/null 2>&1 & echo $!")'])]);

        $pid = (string) ($run['lines'][0]['result']['structuredContent']['value'] ?? '');
        self::assertMatchesRegularExpression('/^"\\d+"$/', $pid, json_encode($run, JSON_THROW_ON_ERROR));
        $this->assertProcessGone(trim($pid, '"'));
    }

    public function test_a_timed_out_eval_stops_what_it_started(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_kill')) {
            self::markTestSkipped('Process groups need ext-posix.');
        }

        $pidFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phel-mcp-pid-' . bin2hex(random_bytes(6));
        $this->cleanup[] = $pidFile;
        $code = sprintf('(php/shell_exec %s)', json_encode('echo $$ > ' . $pidFile . '; exec sleep 60', JSON_UNESCAPED_SLASHES));

        // The deadline also covers booting the child, so it leaves room under
        // load for the shell to write its pid; the sleep still outlasts it.
        $run = $this->mcp([$this->call(1, 'eval', ['code' => $code, 'timeoutSeconds' => 20])]);

        self::assertTrue($run['lines'][0]['result']['structuredContent']['timedOut'] ?? false);
        $this->assertProcessGone(trim((string) @file_get_contents($pidFile)));
    }

    public function test_a_termination_signal_stops_a_running_child(): void
    {
        if (!function_exists('pcntl_signal') || PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Signal handling needs ext-pcntl.');
        }

        $pidFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phel-mcp-pid-' . bin2hex(random_bytes(6));
        $this->cleanup[] = $pidFile;
        $code = sprintf('(php/file_put_contents %s (php/getmypid)) (php/sleep 300)', json_encode($pidFile, JSON_UNESCAPED_SLASHES));
        $process = proc_open(
            [PHP_BINARY, $this->repoRoot() . '/bin/phel', 'mcp'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $this->repoRoot(),
        );
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($this->call(1, 'eval', ['code' => $code, 'timeoutSeconds' => 120]), JSON_THROW_ON_ERROR) . "\n");

        $start = hrtime(true);
        do {
            usleep(50_000);
            // The file exists before the child has written its pid to it.
            $pid = trim((string) @file_get_contents($pidFile));
        } while ($pid === '' && (hrtime(true) - $start) / 1e9 < 60);

        proc_terminate($process, 15);
        $start = hrtime(true);
        while (proc_get_status($process)['running'] && (hrtime(true) - $start) / 1e9 < 60) {
            usleep(50_000);
        }

        $status = proc_get_status($process);
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($process);

        self::assertFalse($status['running'], 'the server still runs 60 seconds after SIGTERM');
        self::assertSame(143, $status['exitcode']);
        $this->assertProcessGone($pid);
    }
}
