<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mcp;

use Override;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_key_exists;
use function array_map;
use function bin2hex;
use function dirname;
use function escapeshellarg;
use function exec;
use function explode;
use function file_put_contents;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function random_bytes;
use function realpath;
use function sprintf;
use function sys_get_temp_dir;
use function trim;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_OS_FAMILY;

/**
 * Drives `phel mcp` as a subprocess, one JSON-RPC message per stdin line,
 * through the acceptance checks of #3931.
 */
abstract class AbstractMcpCommandTestCase extends TestCase
{
    /** A fresh project compiles cold; under CI load that has passed 30 seconds. */
    protected const int COLD_PROJECT_TIMEOUT = 300;

    protected const array META = [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => [],
    ];

    protected const array TOOLS = ['eval', 'test', 'lint', 'explain', 'doc', 'analyze', 'resolve', 'references', 'complete'];

    /** @var list<string> files and directories a test made */
    protected array $cleanup = [];

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            exec('rm -rf ' . escapeshellarg($path));
        }
    }

    protected function assertProcessGone(string $pid): void
    {
        self::assertMatchesRegularExpression('/^\d+$/', $pid, 'the child wrote its pid');
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        exec('ps -p ' . escapeshellarg($pid) . ' -o pid=', $out);
        self::assertSame([], $out, sprintf('child %s is still running', $pid));
    }

    /**
     * Closed stdin shuts the server down after a grace, which a cold compile
     * cache can outlast, so stdin stays open until the replies arrived.
     *
     * @param list<array<string, mixed>|string> $messages
     * @param false|int|null                    $replies  how many replies to wait for before closing stdin;
     *                                                    null: one per request and per line that is not JSON;
     *                                                    false: close it at once, as a `printf` pipe does
     * @param list<string>                      $options  options after `phel mcp`
     *
     * @return array{exitCode: int, lines: list<array<string, mixed>>, stderr: string}
     */
    protected function mcp(array $messages, ?string $cwd = null, int|false|null $replies = null, array $options = []): array
    {
        $stdin = '';
        $expected = 0;
        foreach ($messages as $message) {
            $stdin .= (is_string($message) ? $message : json_encode($message, JSON_THROW_ON_ERROR)) . "\n";
            $expected += is_string($message) || array_key_exists('id', $message) ? 1 : 0;
        }

        $result = Subprocess::run(
            [PHP_BINARY, $this->repoRoot() . '/bin/phel', 'mcp', ...$options],
            $cwd ?? $this->repoRoot(),
            $stdin,
            null,
            $replies === false ? null : $replies ?? $expected,
            // One server run can hold several calls with a cold-project deadline each.
            3 * self::COLD_PROJECT_TIMEOUT,
        );
        $stdout = trim($result->stdout);

        // Every stdout line must be one JSON-RPC message: nothing else may reach it.
        $lines = $stdout === '' ? [] : array_map(
            static fn(string $line): mixed => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            explode("\n", $stdout),
        );
        foreach ($lines as $line) {
            self::assertSame('2.0', $line['jsonrpc'] ?? null, $result->stdout);
        }

        /** @var list<array<string, mixed>> $lines */
        return ['exitCode' => $result->exitCode, 'lines' => $lines, 'stderr' => $result->stderr];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    protected function request(int $id, string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => ['_meta' => self::META, ...$params]];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    protected function call(int $id, string $tool, array $arguments): array
    {
        return $this->request($id, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);
    }

    protected function project(): string
    {
        $dir = realpath(sys_get_temp_dir()) . '/phel-mcp-project-' . bin2hex(random_bytes(6));
        mkdir($dir . '/src/app', 0o755, true);
        mkdir($dir . '/tests/app', 0o755, true);
        mkdir($dir . '/vendor', 0o755, true);
        file_put_contents($dir . '/vendor/autoload.php', sprintf("<?php return require '%s/vendor/autoload.php';\n", $this->repoRoot()));
        file_put_contents(
            $dir . '/phel-config.php',
            "<?php\nreturn new \\Phel\\Config\\PhelConfig()\n    ->withSrcDirs(['src'])->withTestDirs(['tests'])->withVendorDir('');\n",
        );
        file_put_contents($dir . '/src/app/calc.phel', "(ns app.calc)\n\n(println \"loading app.calc\")\n\n(defn add\n  \"Adds two numbers.\"\n  [a b]\n  (+ a b))\n");
        file_put_contents($dir . '/src/app/main.phel', "(ns app.main\n  (:require app.calc :as calc))\n\n(defn run []\n  (calc/add 1 2))\n");
        file_put_contents(
            $dir . '/tests/app/calc_test.phel',
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n(deftest adds\n  (is (= 3 (calc/add 1 2))))\n",
        );
        file_put_contents(
            $dir . '/tests/app/failing_test.phel',
            "(ns app.failing-test\n  (:require phel.test :refer [deftest is]))\n\n(deftest sums\n  (is (= 4 (+ 1 2)) \"wrong sum\"))\n",
        );

        $this->cleanup[] = $dir;

        return $dir;
    }

    protected function repoRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
