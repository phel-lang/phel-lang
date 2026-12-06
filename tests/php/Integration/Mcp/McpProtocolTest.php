<?php

declare(strict_types=1);

namespace PhelTest\Integration\Mcp;

use PhelTest\Support\Subprocess;

use function array_column;
use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function in_array;
use function json_decode;
use function random_bytes;
use function sys_get_temp_dir;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * The protocol side of `phel mcp`: discovery, handshakes, tool calls that
 * need no project, and protocol errors (#3931).
 */
final class McpProtocolTest extends AbstractMcpCommandTestCase
{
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
}
