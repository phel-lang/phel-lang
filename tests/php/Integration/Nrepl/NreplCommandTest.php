<?php

declare(strict_types=1);

namespace PhelTest\Integration\Nrepl;

use Phel\Nrepl\Domain\Bencode\BencodeEncoder;
use Phel\Nrepl\Domain\Bencode\BencodeStreamDecoder;
use PHPUnit\Framework\TestCase;

use function array_merge;
use function bin2hex;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function is_dir;
use function is_file;
use function is_resource;
use function microtime;
use function mkdir;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function realpath;
use function rmdir;
use function scandir;
use function sprintf;
use function stream_set_timeout;
use function stream_socket_client;
use function sys_get_temp_dir;
use function trim;
use function unlink;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use const SIGKILL;

/**
 * End-to-end for `phel nrepl` in a process of its own.
 */
final class NreplCommandTest extends TestCase
{
    private string $binPath;

    private string $projectDir;

    /** @var resource|null */
    private mixed $process = null;

    protected function setUp(): void
    {
        $this->binPath = dirname(__DIR__, 4) . '/bin/phel';

        $this->projectDir = realpath(sys_get_temp_dir())
            . DIRECTORY_SEPARATOR . 'phel-nrepl-port-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir, 0o755, true);
        file_put_contents(
            $this->projectDir . DIRECTORY_SEPARATOR . 'phel-config.php',
            "<?php\n\nreturn (new \\Phel\\Config\\PhelConfig());\n",
        );
    }

    protected function tearDown(): void
    {
        $this->killServer();

        @unlink($this->portFile());
        @unlink($this->projectDir . DIRECTORY_SEPARATOR . 'phel-config.php');
        @unlink($this->projectDir . DIRECTORY_SEPARATOR . 'server.log');
        @rmdir($this->projectDir);
    }

    /**
     * The server writes a Clojure-standard `.nrepl-port` file in the CWD once
     * it is listening, and the file is removed again when the server stops,
     * here through SIGTERM, the way editors and process managers stop it.
     */
    public function test_writes_port_file_while_running_and_removes_it_on_sigterm(): void
    {
        if (!function_exists('pcntl_signal')) {
            self::markTestSkipped('ext-pcntl is required for signal-based shutdown.');
        }

        $logFile = $this->projectDir . DIRECTORY_SEPARATOR . 'server.log';
        $port = $this->startServer($logFile);
        $process = $this->process;
        self::assertGreaterThan(0, $port);

        // The file must name the socket the server is actually listening on.
        $client = @stream_socket_client(
            sprintf('tcp://127.0.0.1:%d', $port),
            $errno,
            $errstr,
            5.0,
        );
        self::assertNotFalse($client, sprintf('Port %d from .nrepl-port refuses connections: %s', $port, $errstr));
        fclose($client);

        self::assertTrue(proc_terminate($process), 'could not SIGTERM the server');
        $exitCode = $this->waitForExit($process);
        $this->process = null;

        self::assertSame(
            0,
            $exitCode,
            sprintf(
                'server should shut down gracefully, got %d (-1 means it was killed by a signal '
                . 'rather than handling SIGTERM); log: %s',
                $exitCode,
                (string) @file_get_contents($logFile),
            ),
        );
        self::assertTrue(
            $this->waitForPortFileRemoval(),
            'the port file should be gone once the server has exited',
        );
    }

    /**
     * As at the terminal, and not in `user` alone (#4310).
     */
    public function test_each_namespace_has_the_names_of_a_prompt(): void
    {
        $port = $this->startServer($this->projectDir . DIRECTORY_SEPARATOR . 'server.log');
        $client = stream_socket_client(sprintf('tcp://127.0.0.1:%d', $port), timeout: 5.0);
        self::assertIsResource($client);
        stream_set_timeout($client, 30);

        $session = $this->request($client, ['op' => 'clone'])['new-session'];
        $eval = fn(string $code): array => $this->request($client, ['op' => 'eval', 'code' => $code, 'session' => $session]);

        self::assertSame('my-app.core', $eval('(ns my-app.core)')['ns']);
        self::assertSame('phel.walk', $eval("(require 'phel.walk :as w)")['value'] ?? null);
        self::assertSame('[2 3]', $eval('(w/postwalk (fn [x] (if (int? x) (inc x) x)) [1 2])')['value'] ?? null);
        self::assertStringContainsString('(nil? x)', (string) ($eval('(doc nil?)')['out'] ?? ''));
        self::assertSame('true', $eval('(> (count (repl/ns-list)) 5)')['value'] ?? null);
        fclose($client);
    }

    private function startServer(string $logFile): int
    {
        // Array form on purpose: a string command runs through `/bin/sh`, and
        // proc_terminate() would then signal the shell rather than the server,
        // which reads back as a signal-killed exit instead of a clean one.
        $process = proc_open(
            [PHP_BINARY, $this->binPath, 'nrepl', '--port=0'],
            [
                1 => ['file', $logFile, 'a'],
                2 => ['file', $logFile, 'a'],
            ],
            $pipes,
            $this->projectDir,
        );
        self::assertIsResource($process, 'proc_open failed');
        $this->process = $process;

        return $this->waitForPortFile($process, $logFile);
    }

    /**
     * @param resource             $client
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed> all responses as one
     */
    private function request(mixed $client, array $request): array
    {
        fwrite($client, new BencodeEncoder()->encode($request));
        $decoder = new BencodeStreamDecoder();
        $answer = [];
        while (!isset($answer['status'])) {
            $chunk = fread($client, 65_536);
            self::assertNotFalse($chunk);
            self::assertNotSame('', $chunk, 'no answer to ' . $request['op']);
            $decoder->feed($chunk);
            $answer = array_merge($answer, ...$decoder->drain());
        }

        return $answer;
    }

    /**
     * The file is removed as the process exits, so give the filesystem the
     * same courtesy the startup side gets rather than racing the last syscall.
     */
    private function waitForPortFileRemoval(): bool
    {
        $deadline = microtime(true) + 60.0;
        while (microtime(true) < $deadline) {
            if (!is_file($this->portFile())) {
                return true;
            }

            usleep(100_000);
        }

        return false;
    }

    private function portFile(): string
    {
        return $this->projectDir . DIRECTORY_SEPARATOR . '.nrepl-port';
    }

    /**
     * @param resource $process
     */
    private function waitForPortFile(mixed $process, string $logFile): int
    {
        $deadline = microtime(true) + 60.0;
        while (microtime(true) < $deadline) {
            if (is_file($this->portFile())) {
                $port = (int) trim((string) file_get_contents($this->portFile()));
                if ($port > 0) {
                    return $port;
                }
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                self::fail(sprintf(
                    'nREPL server exited before writing .nrepl-port; log: %s',
                    (string) @file_get_contents($logFile),
                ));
            }

            usleep(100_000);
        }

        self::fail(sprintf(
            'Timed out waiting for .nrepl-port; log: %s',
            (string) @file_get_contents($logFile),
        ));
    }

    /**
     * @param resource $process
     */
    private function waitForExit(mixed $process): int
    {
        $deadline = microtime(true) + 60.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                // proc_get_status() reaps the child itself, so proc_close()
                // finds nothing left to wait for and answers -1. The real
                // exit code is only in this status array.
                $exitCode = $status['exitcode'];
                proc_close($process);

                return $exitCode;
            }

            usleep(100_000);
        }

        proc_terminate($process, SIGKILL);
        proc_close($process);

        self::fail('nREPL server did not exit within 60s of SIGTERM');
    }

    private function killServer(): void
    {
        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                proc_terminate($this->process, SIGKILL);
            }

            proc_close($this->process);
            $this->process = null;
        }

        // The server may have created a cache dir next to phel-config.php.
        $cacheDir = $this->projectDir . DIRECTORY_SEPARATOR . '.phel';
        if (is_dir($cacheDir)) {
            $this->removeTree($cacheDir);
        }
    }

    private function removeTree(string $dir): void
    {
        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.') {
                continue;
            }

            if ($entry === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
