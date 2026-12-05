<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mcp;

use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_map;
use function bin2hex;
use function dirname;
use function escapeshellarg;
use function exec;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function hrtime;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function random_bytes;
use function realpath;
use function sprintf;
use function sys_get_temp_dir;

use function trim;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PHP_BINARY;
use const PHP_OS_FAMILY;

/**
 * Drives `phel mcp` as a subprocess, one JSON-RPC message per stdin line,
 * through the acceptance checks of #3931.
 */
final class McpCommandTest extends TestCase
{
    private const array META = [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => [],
    ];

    private const array TOOLS = ['eval', 'test', 'lint', 'explain', 'doc', 'analyze', 'resolve', 'references', 'complete'];

    private ?string $project = null;

    protected function tearDown(): void
    {
        if ($this->project !== null) {
            exec('rm -rf ' . escapeshellarg($this->project));
        }
    }

    public function test_modern_discovery_and_the_tool_list(): void
    {
        $run = $this->mcp([
            $this->request(1, 'server/discover'),
            $this->request(2, 'tools/list'),
        ]);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        [$discover, $list] = $run['lines'];
        self::assertContains('2026-07-28', $discover['result']['supportedVersions']);
        self::assertArrayHasKey('tools', $discover['result']['capabilities']);
        self::assertSame('complete', $discover['result']['resultType']);
        self::assertSame('complete', $list['result']['resultType']);
        self::assertSame(self::TOOLS, array_column($list['result']['tools'], 'name'));
        foreach ($list['result']['tools'] as $tool) {
            self::assertSame('object', $tool['inputSchema']['type'], $tool['name']);
            self::assertIsString($tool['description']);
            self::assertSame(
                $tool['name'] !== 'eval' && $tool['name'] !== 'test',
                $tool['annotations']['readOnlyHint'],
                $tool['name'],
            );
        }
    }

    /**
     * The doc `agent-install` ships tells agents which tool replaces which
     * shell command. TOOLS is the live `tools/list`, pinned by the test above.
     */
    public function test_the_agent_docs_list_every_tool_in_order(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 4) . '/resources/agents/mcp-tools.md');
        preg_match_all('/^\| `([a-z]+)` \|/m', $doc, $matches);

        self::assertSame(self::TOOLS, $matches[1]);
    }

    public function test_legacy_handshake(): void
    {
        $run = $this->mcp([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => [],
                'clientInfo' => ['name' => 'test', 'version' => '1'],
            ]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        ]);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame([1, 2], array_column($run['lines'], 'id'));
        $initialize = $run['lines'][0]['result'];
        self::assertSame('2025-11-25', $initialize['protocolVersion']);
        self::assertArrayHasKey('tools', $initialize['capabilities']);
        self::assertSame('phel', $initialize['serverInfo']['name']);
        self::assertSame(self::TOOLS, array_column($run['lines'][1]['result']['tools'], 'name'));
    }

    public function test_an_unsupported_protocol_version(): void
    {
        $run = $this->mcp([[
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '1900-01-01', 'io.modelcontextprotocol/clientCapabilities' => []]],
        ]]);

        $error = $run['lines'][0]['error'];
        self::assertSame(-32022, $error['code']);
        self::assertContains('2026-07-28', $error['data']['supported']);
    }

    public function test_eval_values_errors_and_output(): void
    {
        $run = $this->mcp([
            $this->call(1, 'eval', ['code' => '(+ 1 2)']),
            $this->call(2, 'eval', ['code' => '(g 1)']),
            $this->call(3, 'eval', ['code' => '(println "hi") 1']),
        ]);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        [$sum, $undefined, $printed] = array_column($run['lines'], 'result');
        self::assertFalse($sum['isError']);
        self::assertSame('3', $sum['structuredContent']['value']);
        self::assertTrue($undefined['isError']);
        self::assertSame('PHEL001', $undefined['structuredContent']['errorCode']);
        self::assertSame('compile', $undefined['structuredContent']['phase']);
        self::assertSame(2, $undefined['structuredContent']['column']);
        self::assertFalse($printed['isError']);
        self::assertSame("hi\n", $printed['structuredContent']['output']);
        self::assertSame($sum['structuredContent'], json_decode($sum['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_eval_stops_at_the_deadline_and_the_server_keeps_answering(): void
    {
        $pidFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phel-mcp-pid-' . bin2hex(random_bytes(6));
        $code = sprintf('(php/file_put_contents %s (php/getmypid)) (loop [] (recur))', json_encode($pidFile, JSON_UNESCAPED_SLASHES));

        $start = hrtime(true);
        $run = $this->mcp([
            $this->call(1, 'eval', ['code' => $code, 'timeoutSeconds' => 2]),
            $this->request(2, 'tools/list'),
        ]);
        $seconds = (hrtime(true) - $start) / 1e9;

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        $timedOut = $run['lines'][0]['result'];
        self::assertTrue($timedOut['isError']);
        self::assertTrue($timedOut['structuredContent']['timedOut']);
        self::assertStringContainsString('timed out after 2 seconds', (string) $timedOut['structuredContent']['error']);
        self::assertSame(self::TOOLS, array_column($run['lines'][1]['result']['tools'], 'name'));
        self::assertLessThan(6.0, $seconds, 'the deadline should stop the loop after about 2 seconds');
        $this->assertProcessGone(trim((string) @file_get_contents($pidFile)));
        @unlink($pidFile);
    }

    public function test_a_cancelled_eval_is_stopped_and_gets_no_reply(): void
    {
        $start = hrtime(true);
        $run = $this->mcp([
            $this->call(1, 'eval', ['code' => '(loop [] (recur))', 'timeoutSeconds' => 60]),
            ['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 1, 'reason' => 'test']],
            $this->request(2, 'tools/list'),
        ]);
        $seconds = (hrtime(true) - $start) / 1e9;

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame([2], array_column($run['lines'], 'id'));
        self::assertLessThan(30.0, $seconds, 'the cancellation should stop the child long before its deadline');
    }

    public function test_analyze_reports_the_position_phel_analyze_reports(): void
    {
        $source = "(ns t)\n(defn f [x] (g x))";
        $run = $this->mcp([$this->call(1, 'analyze', ['source' => $source, 'uri' => 't.phel'])]);

        $result = $run['lines'][0]['result'];
        self::assertFalse($result['isError']);
        self::assertCount(1, $result['structuredContent']['diagnostics']);
        $diagnostic = $result['structuredContent']['diagnostics'][0];
        self::assertSame(
            ['code' => 'PHEL001', 'uri' => 't.phel', 'startLine' => 2, 'startCol' => 14, 'endCol' => 15],
            ['code' => $diagnostic['code'], 'uri' => $diagnostic['uri'], 'startLine' => $diagnostic['startLine'], 'startCol' => $diagnostic['startCol'], 'endCol' => $diagnostic['endCol']],
        );

        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phel-mcp-analyze-' . bin2hex(random_bytes(6)) . '.phel';
        file_put_contents($file, $source);
        $cli = Subprocess::run([PHP_BINARY, $this->repoRoot() . '/bin/phel', 'analyze', $file], $this->repoRoot());
        @unlink($file);
        $cliDiagnostic = json_decode($cli->stdout, true, 512, JSON_THROW_ON_ERROR)[0];
        self::assertSame(
            [$diagnostic['startLine'], $diagnostic['startCol'], $diagnostic['endLine'], $diagnostic['endCol']],
            [$cliDiagnostic['startLine'], $cliDiagnostic['startCol'], $cliDiagnostic['endLine'], $cliDiagnostic['endCol']],
        );
    }

    public function test_explain_known_and_unknown_codes(): void
    {
        $run = $this->mcp([
            $this->call(1, 'explain', ['code' => 'PHEL001']),
            $this->call(2, 'explain', ['code' => 'PHEL99999']),
        ]);

        [$known, $unknown] = array_column($run['lines'], 'result');
        self::assertFalse($known['isError']);
        self::assertSame('Undefined symbol', $known['structuredContent']['title']);
        self::assertTrue($unknown['isError']);
    }

    public function test_protocol_errors_and_the_server_keeps_answering(): void
    {
        $run = $this->mcp([
            $this->call(1, 'nope', []),
            $this->request(2, 'nope/nope'),
            'this is not json',
            $this->request(3, 'tools/list'),
        ]);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame(-32602, $run['lines'][0]['error']['code']);
        self::assertSame(-32601, $run['lines'][1]['error']['code']);
        self::assertSame(-32700, $run['lines'][2]['error']['code']);
        self::assertNull($run['lines'][2]['id']);
        self::assertSame(3, $run['lines'][3]['id']);
        self::assertArrayHasKey('result', $run['lines'][3]);
    }

    public function test_project_tools_in_a_project_that_prints_while_it_loads(): void
    {
        $project = $this->project();
        $run = $this->mcp([
            $this->call(1, 'test', ['paths' => ['tests/app/calc_test.phel']]),
            $this->call(2, 'test', ['paths' => ['tests/app/failing_test.phel']]),
            $this->call(3, 'lint', ['paths' => ['src']]),
            $this->call(4, 'doc', ['search' => 'reduce-kv']),
            $this->call(5, 'resolve', ['namespace' => 'app.main', 'symbol' => 'app.calc/add']),
            $this->call(6, 'references', ['namespace' => 'app.calc', 'symbol' => 'add']),
            $this->call(7, 'complete', ['source' => "(ns app.main)\n(reduce-", 'line' => 2, 'col' => 9]),
            $this->call(8, 'analyze', ['path' => 'src/app/main.phel']),
        ], $project);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        [$passing, $failing, $lint, $doc, $resolve, $references, $complete, $analyze] = array_column($run['lines'], 'result');

        self::assertFalse($passing['isError'], json_encode($passing, JSON_THROW_ON_ERROR));
        self::assertSame(['tests' => 1, 'failures' => 0, 'errors' => 0, 'skipped' => 0], $passing['structuredContent']['counts']);
        self::assertTrue($failing['isError']);
        self::assertSame('wrong sum', $failing['structuredContent']['failed'][0]['message']);
        self::assertSame([], $lint['structuredContent']['diagnostics']);
        self::assertSame('core/reduce-kv', $doc['structuredContent']['matches'][0]['name']);
        self::assertSame('add', $resolve['structuredContent']['definition']['name']);
        self::assertStringEndsWith('calc.phel', $resolve['structuredContent']['definition']['uri']);
        self::assertNotSame([], $references['structuredContent']['references']);
        self::assertContains('reduce-kv', array_column($complete['structuredContent']['completions'], 'label'));
        self::assertSame([], $analyze['structuredContent']['diagnostics']);
        self::assertStringContainsString('loading app.calc', $run['stderr']);
    }

    private function assertProcessGone(string $pid): void
    {
        self::assertMatchesRegularExpression('/^\d+$/', $pid, 'the child wrote its pid');
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        exec('ps -p ' . escapeshellarg($pid) . ' -o pid=', $out);
        self::assertSame([], $out, sprintf('child %s is still running', $pid));
    }

    /**
     * @param list<array<string, mixed>|string> $messages
     *
     * @return array{exitCode: int, lines: list<array<string, mixed>>, stderr: string}
     */
    private function mcp(array $messages, ?string $cwd = null): array
    {
        $stdin = '';
        foreach ($messages as $message) {
            $stdin .= (is_string($message) ? $message : json_encode($message, JSON_THROW_ON_ERROR)) . "\n";
        }

        $result = Subprocess::run([PHP_BINARY, $this->repoRoot() . '/bin/phel', 'mcp'], $cwd ?? $this->repoRoot(), $stdin);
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
    private function request(int $id, string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => ['_meta' => self::META, ...$params]];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(int $id, string $tool, array $arguments): array
    {
        return $this->request($id, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);
    }

    private function project(): string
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

        return $this->project = $dir;
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
