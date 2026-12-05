<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mcp;

use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_values;
use function basename;
use function bin2hex;
use function dirname;
use function escapeshellarg;
use function exec;
use function explode;
use function fclose;
use function fgets;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function fwrite;
use function hrtime;
use function in_array;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function realpath;
use function sprintf;
use function str_ends_with;
use function stream_set_timeout;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function usleep;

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
    /** A fresh project compiles cold; under CI load that has passed 30 seconds. */
    private const int COLD_PROJECT_TIMEOUT = 300;

    private const array META = [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => [],
    ];

    private const array TOOLS = ['eval', 'test', 'lint', 'explain', 'doc', 'analyze', 'resolve', 'references', 'complete'];

    /** @var list<string> files and directories a test made */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            exec('rm -rf ' . escapeshellarg($path));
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
            // Read-only only where no project code runs.
            self::assertSame(
                in_array($tool['name'], ['explain', 'resolve', 'references', 'complete'], true),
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
        preg_match_all('/^\| `([a-z]+)` \| ([^|]+) \|/m', $doc, $matches);

        self::assertSame(self::TOOLS, $matches[1]);

        $run = $this->mcp([$this->request(1, 'tools/list')]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        $schemas = array_column($run['lines'][0]['result']['tools'], 'inputSchema', 'name');
        foreach (array_combine($matches[1], $matches[2]) as $tool => $use) {
            preg_match_all('/`([a-z_]+)`/', $use, $named);
            $properties = array_keys($schemas[$tool]['properties'] ?? []);
            $required = $schemas[$tool]['required'] ?? [];
            self::assertSame([], array_diff($named[1], $properties), $tool . ': the row names an argument the tool lacks');
            if (str_contains($use, 'all or')) {
                self::assertSame([], $required, $tool . ': "all or" means no argument is required');
            }
        }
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
        $this->cleanup[] = $pidFile;
        $code = sprintf('(php/file_put_contents %s (php/getmypid)) (println "hi") (loop [] (recur))', json_encode($pidFile, JSON_UNESCAPED_SLASHES));

        // A first call that finishes warms the compiled-code cache, so the
        // timed call reaches its loop well inside 2 seconds.
        $this->mcp([$this->call(1, 'eval', ['code' => '(+ 1 2)'])]);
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
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame('hi', $timedOut['structuredContent']['output'], 'what it printed before the deadline (ext-pcntl)');
        }

        self::assertSame(self::TOOLS, array_column($run['lines'][1]['result']['tools'], 'name'));
        self::assertLessThan(6.0, $seconds, 'the deadline should stop the loop after about 2 seconds');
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
            ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'nope/nope'],
        ]);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame(-32602, $run['lines'][0]['error']['code']);
        self::assertSame(-32601, $run['lines'][1]['error']['code']);
        self::assertSame(-32700, $run['lines'][2]['error']['code']);
        self::assertArrayNotHasKey('id', $run['lines'][2], 'an unreadable id is omitted');
        self::assertSame(3, $run['lines'][3]['id']);
        self::assertArrayHasKey('result', $run['lines'][3]);
        self::assertSame(-32601, $run['lines'][4]['error']['code'], 'an unknown method without _meta is still -32601');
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
            $this->call(9, 'doc', ['search' => 'app.calc/add']),
        ], $project, 9);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        [$passing, $failing, $lint, $doc, $resolve, $references, $complete, $analyze, $projectDoc] = array_column($run['lines'], 'result');

        self::assertFalse($passing['isError'], json_encode($passing, JSON_THROW_ON_ERROR));
        self::assertSame(['tests' => 1, 'failures' => 0, 'errors' => 0, 'skipped' => 0], $passing['structuredContent']['counts']);
        self::assertTrue($failing['isError']);
        self::assertSame('wrong sum; Form: (= 4 (+ 1 2)); expected: 4; actual: 3', $failing['structuredContent']['failed'][0]['message']);
        self::assertSame([], $lint['structuredContent']['diagnostics']);
        self::assertSame('core/reduce-kv', $doc['structuredContent']['matches'][0]['name']);
        self::assertSame('add', $resolve['structuredContent']['definition']['name']);
        self::assertStringEndsWith('calc.phel', $resolve['structuredContent']['definition']['uri']);
        $referenceUris = array_column($references['structuredContent']['references'], 'uri');
        self::assertNotEmpty(array_filter($referenceUris, static fn(string $uri): bool => str_ends_with($uri, 'main.phel')), 'the calc/add use through its alias');
        self::assertContains('reduce-kv', array_column($complete['structuredContent']['completions'], 'label'));
        self::assertSame([], $analyze['structuredContent']['diagnostics']);
        self::assertSame('app.calc/add', $projectDoc['structuredContent']['matches'][0]['name'], 'doc loads the project in its child');
    }

    public function test_project_code_that_writes_stdout_and_exits_cannot_take_the_server_down(): void
    {
        $project = $this->project();
        file_put_contents(
            $project . '/src/app/hostile.phel',
            "(ns app.hostile)\n(php/fwrite php/STDOUT \"raw stdout\\n\")\n(defn helper [x] x)\n(php/exit 7)\n",
        );
        file_put_contents($project . '/src/app/uses_hostile.phel', "(ns app.uses-hostile\n  (:require app.hostile :as h))\n(defn f [x] (h/helper x))\n");

        $run = $this->mcp([
            $this->call(1, 'analyze', ['path' => 'src/app/uses_hostile.phel']),
            $this->call(2, 'references', ['namespace' => 'app.hostile', 'symbol' => 'helper']),
            $this->request(3, 'tools/list'),
        ], $project, 3);

        // mcp() already checked that every stdout line is a JSON-RPC message.
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame([1, 2, 3], array_column($run['lines'], 'id'));
        $analyze = $run['lines'][0]['result'];
        self::assertTrue($analyze['isError']);
        self::assertSame(7, $analyze['structuredContent']['exitCode']);
        self::assertStringContainsString('raw stdout', (string) $analyze['structuredContent']['output']);
        self::assertSame([[3, 16, 3, 22]], array_map(
            static fn(array $r): array => [$r['line'], $r['col'], $r['endLine'], $r['endCol']],
            array_values(array_filter($run['lines'][1]['result']['structuredContent']['references'], static fn(array $r): bool => str_ends_with($r['uri'], 'uses_hostile.phel'))),
        ), 'the use through the h alias, spanning helper');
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
        while (proc_get_status($process)['running'] && (hrtime(true) - $start) / 1e9 < 10) {
            usleep(50_000);
        }

        $status = proc_get_status($process);
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($process);

        self::assertFalse($status['running'], 'the server still runs 10 seconds after SIGTERM');
        self::assertSame(143, $status['exitcode'], '128 + SIGTERM');
    }

    public function test_what_agents_need_from_a_project(): void
    {
        $project = $this->project();
        file_put_contents($project . '/src/app/user_repository.phel', "(ns app.user-repository)\n\n(defn find-user\n  \"Finds a user.\"\n  [id]\n  id)\n");
        file_put_contents($project . '/src/app/uses_refer.phel', "(ns app.uses-refer\n  (:require app.calc :refer [add]))\n\n(defn twice [x]\n  (add x x))\n");
        file_put_contents($project . '/src/app/uses_repo.phel', "(ns app.uses-repo\n  (:require app.user-repository :as repo))\n\n(defn load [id]\n  (repo/find-user id))\n");
        file_put_contents($project . '/tests/app/plain_failing_test.phel', "(ns app.plain-failing-test\n  (:require phel.test :refer [deftest is]))\n\n(deftest sums\n  (is (= 4 (+ 1 2))))\n");

        $run = $this->mcp([
            $this->call(1, 'test', ['paths' => ['tests']]),
            $this->call(2, 'doc', ['search' => 'add']),
            $this->call(3, 'doc', ['search' => 'find-user']),
            $this->call(4, 'doc', ['search' => 'join', 'namespaces' => ['string']]),
            $this->call(5, 'references', ['namespace' => 'app.uses-refer', 'symbol' => 'add']),
            $this->call(6, 'eval', ['code' => '(map (fn [y] (throw (new \Exception "lazy"))) [1 2])', 'timeoutSeconds' => self::COLD_PROJECT_TIMEOUT]),
            $this->call(7, 'eval', ['code' => '(php/fwrite php/STDERR "to stderr") 1']),
            $this->call(8, 'eval', ['code' => '(php/str_repeat "x" 2000000000)']),
            $this->call(9, 'resolve', ['namespace' => 'app.uses-repo', 'symbol' => 'repo/find-user']),
            $this->call(10, 'references', ['namespace' => 'app.uses-repo', 'symbol' => 'repo/find-user']),
        ], $project);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        [$tests, $docAdd, $docHyphen, $docShort, $references, $lazy, $stderr, $memory, $aliasResolve, $aliasReferences] = array_column($run['lines'], 'result');

        // A directory runs every test file under it.
        self::assertSame(3, $tests['structuredContent']['counts']['tests'], json_encode($tests, JSON_THROW_ON_ERROR));
        $messages = array_column($tests['structuredContent']['failed'], 'message');
        self::assertContains('wrong sum; Form: (= 4 (+ 1 2)); expected: 4; actual: 3', $messages);
        self::assertContains('Form: (= 4 (+ 1 2)); expected: 4; actual: 3', $messages, 'a failure without a message still says why');

        $addMatch = array_values(array_filter($docAdd['structuredContent']['matches'], static fn(array $m): bool => $m['name'] === 'app.calc/add'));
        self::assertCount(1, $addMatch, 'the bare name finds the project function');
        self::assertArrayNotHasKey('description', $addMatch[0]);
        self::assertArrayNotHasKey('githubUrl', $addMatch[0], 'project code is not in the phel-lang repository');
        self::assertArrayHasKey('matchesOmitted', $docAdd['structuredContent']);

        $hyphen = $docHyphen['structuredContent']['matches'][0];
        self::assertSame('app.user-repository/find-user', $hyphen['name']);
        self::assertSame('(:require app.user-repository :refer [find-user])', $hyphen['require']);

        self::assertSame('string/join', $docShort['structuredContent']['matches'][0]['name']);

        $referUris = array_column($references['structuredContent']['references'], 'uri');
        self::assertCount(2, array_filter($referUris, static fn(string $uri): bool => str_ends_with($uri, 'uses_refer.phel')), 'the :refer entry and the use');

        self::assertTrue($lazy['isError']);
        self::assertSame(['lazy', 'Exception', 'print'], [$lazy['structuredContent']['error'], $lazy['structuredContent']['exceptionClass'], $lazy['structuredContent']['phase']]);

        self::assertSame('to stderr', $stderr['structuredContent']['stderr']);

        self::assertTrue($memory['isError']);
        self::assertStringContainsString('Allowed memory size', (string) $memory['structuredContent']['log']);

        self::assertSame('app.user-repository/find-user', $aliasResolve['structuredContent']['definition']['namespace'] . '/' . $aliasResolve['structuredContent']['definition']['name']);
        self::assertContains($project . '/src/app/uses_repo.phel', array_column($aliasReferences['structuredContent']['references'], 'uri'));
    }

    public function test_a_noisy_config_reaches_neither_the_protocol_stream_nor_the_tools(): void
    {
        $project = $this->project();
        file_put_contents($project . '/phel-config.php', "<?php\necho \"config says hi\\n\";\n" . substr((string) file_get_contents($project . '/phel-config.php'), 6));

        // mcp() checks that every stdout line is a JSON-RPC message.
        $run = $this->mcp([
            $this->call(1, 'explain', ['code' => 'PHEL001']),
            $this->call(2, 'lint', ['paths' => ['src']]),
        ], $project);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame('PHEL001', $run['lines'][0]['result']['structuredContent']['code'] ?? null, json_encode($run['lines'][0], JSON_THROW_ON_ERROR));
        self::assertFalse($run['lines'][1]['result']['isError']);
        self::assertStringContainsString('config says hi', (string) $run['stderr']);
    }

    public function test_a_dependency_that_throws_while_loading_is_reported_at_its_line(): void
    {
        $project = $this->project();
        file_put_contents($project . '/src/app/broken.phel', "(ns app.broken)\n\n(defn ok [] 1)\n(throw (new \\Exception \"load failed\"))\n");

        $run = $this->mcp([$this->call(1, 'eval', ['code' => "(ns user (:require app.broken))\n(app.broken/ok)", 'timeoutSeconds' => self::COLD_PROJECT_TIMEOUT])], $project);

        $error = $run['lines'][0]['result']['structuredContent'];
        self::assertSame('load failed', $error['error']);
        self::assertStringEndsWith('broken.phel', (string) $error['file']);
        self::assertSame(4, $error['line']);
    }

    public function test_paths_outside_the_project_are_refused(): void
    {
        $project = $this->project();
        file_put_contents(dirname($project) . '/' . basename($project) . '-secret.env', 'SECRET=1');
        $this->cleanup[] = dirname($project) . '/' . basename($project) . '-secret.env';

        $run = $this->mcp([
            $this->call(1, 'analyze', ['path' => '../' . basename($project) . '-secret.env']),
            $this->call(2, 'test', ['paths' => ['..']]),
            $this->call(3, 'lint', ['paths' => [sys_get_temp_dir()]]),
        ], $project);

        foreach ($run['lines'] as $line) {
            self::assertTrue($line['result']['isError']);
            self::assertStringContainsString('outside the project directory', (string) $line['result']['structuredContent']['error']);
            self::assertStringNotContainsString('SECRET', json_encode($line, JSON_THROW_ON_ERROR));
        }
    }

    public function test_project_dir_serves_a_project_from_another_directory(): void
    {
        $project = $this->project();
        $elsewhere = sys_get_temp_dir();
        $code = "(ns user (:require app.calc :as c))\n(c/add 2 3)";

        $withOption = $this->mcp([$this->call(1, 'eval', ['code' => $code, 'timeoutSeconds' => self::COLD_PROJECT_TIMEOUT])], $elsewhere, null, ['--project-dir', $project]);
        $fromSubdirectory = $this->mcp([$this->call(1, 'eval', ['code' => $code, 'timeoutSeconds' => self::COLD_PROJECT_TIMEOUT])], $project . '/src/app');

        self::assertSame('5', $withOption['lines'][0]['result']['structuredContent']['value'] ?? null, json_encode($withOption, JSON_THROW_ON_ERROR));
        self::assertSame('5', $fromSubdirectory['lines'][0]['result']['structuredContent']['value'] ?? null, json_encode($fromSubdirectory, JSON_THROW_ON_ERROR));
    }

    public function test_project_dir_loads_the_project_autoloader_and_keeps_its_output_off_stdout(): void
    {
        $project = $this->project();
        file_put_contents(
            $project . '/vendor/autoload.php',
            sprintf("<?php\necho \"autoload says hi\\n\";\nfunction phel_mcp_test_src_dirs(): array { return ['src']; }\nreturn require '%s/vendor/autoload.php';\n", $this->repoRoot()),
        );
        file_put_contents(
            $project . '/phel-config.php',
            "<?php\nreturn new \\Phel\\Config\\PhelConfig()\n    ->withSrcDirs(phel_mcp_test_src_dirs())->withTestDirs(['tests'])->withVendorDir('');\n",
        );

        // mcp() checks that every stdout line is a JSON-RPC message.
        $run = $this->mcp([$this->call(1, 'explain', ['code' => 'PHEL001'])], sys_get_temp_dir(), null, ['--project-dir', $project]);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame('PHEL001', $run['lines'][0]['result']['structuredContent']['code'] ?? null, json_encode($run, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('autoload says hi', (string) $run['stderr']);
    }

    public function test_project_dir_works_when_the_script_path_is_relative(): void
    {
        $project = $this->project();
        $stdin = json_encode($this->call(1, 'explain', ['code' => 'PHEL001']), JSON_THROW_ON_ERROR) . "\n";
        $env = [...getenv(), 'PHEL_OPCACHE_REEXEC' => '1'];
        unset($env['PHEL_OPCACHE_REEXEC_DONE']);

        $result = Subprocess::run([PHP_BINARY, 'bin/phel', 'mcp', '--project-dir', $project], $this->repoRoot(), $stdin, $env, 1);

        self::assertSame(0, $result->exitCode, $result->stderr);
        $reply = json_decode(trim($result->stdout), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('PHEL001', $reply['result']['structuredContent']['code'] ?? null, $result->stdout . $result->stderr);
    }

    public function test_a_project_dir_that_is_not_a_directory_exits_2(): void
    {
        $result = Subprocess::run([PHP_BINARY, $this->repoRoot() . '/bin/phel', 'mcp', '--project-dir', '/no/such/dir'], $this->repoRoot(), '');

        self::assertSame(2, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertStringContainsString('--project-dir "/no/such/dir" is not a directory', $result->stderr);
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
        $code = sprintf('(php/shell_exec %s)', json_encode('echo $$ > ' . $pidFile . '; exec sleep 31', JSON_UNESCAPED_SLASHES));

        $run = $this->mcp([$this->call(1, 'eval', ['code' => $code, 'timeoutSeconds' => 2])]);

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
        $code = sprintf('(php/file_put_contents %s (php/getmypid)) (php/sleep 30)', json_encode($pidFile, JSON_UNESCAPED_SLASHES));
        $process = proc_open(
            [PHP_BINARY, $this->repoRoot() . '/bin/phel', 'mcp'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $this->repoRoot(),
        );
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($this->call(1, 'eval', ['code' => $code, 'timeoutSeconds' => 120]), JSON_THROW_ON_ERROR) . "\n");

        $start = hrtime(true);
        while (!is_file($pidFile) && (hrtime(true) - $start) / 1e9 < 60) {
            usleep(50_000);
        }

        $pid = trim((string) @file_get_contents($pidFile));
        proc_terminate($process, 15);
        $start = hrtime(true);
        while (proc_get_status($process)['running'] && (hrtime(true) - $start) / 1e9 < 10) {
            usleep(50_000);
        }

        $status = proc_get_status($process);
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($process);

        self::assertFalse($status['running'], 'the server still runs 10 seconds after SIGTERM');
        self::assertSame(143, $status['exitcode']);
        $this->assertProcessGone($pid);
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
    /**
     * Closed stdin shuts the server down after a grace, which a cold compile
     * cache can outlast, so stdin stays open until the replies arrived.
     *
     * @param false|int|null $replies how many replies to wait for before closing stdin;
     *                                null: one per request and per line that is not JSON;
     *                                false: close it at once, as a `printf` pipe does
     * @param list<string>   $options options after `phel mcp`
     */
    private function mcp(array $messages, ?string $cwd = null, int|false|null $replies = null, array $options = []): array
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

        $this->cleanup[] = $dir;

        return $dir;
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
