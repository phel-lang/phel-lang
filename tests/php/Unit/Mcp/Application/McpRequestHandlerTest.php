<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Application;

use Closure;
use Phel\Mcp\Application\McpRequestHandler;
use Phel\Mcp\Application\Tool\ToolSchema;
use Phel\Mcp\Application\ToolRegistry;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function json_encode;

use const JSON_THROW_ON_ERROR;

final class McpRequestHandlerTest extends TestCase
{
    private const array META = [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => [],
    ];

    public function test_discover_lists_the_modern_version_and_the_tools_capability(): void
    {
        $result = $this->resultOf($this->handler()->handle($this->request('server/discover')));

        self::assertSame('complete', $result['resultType']);
        self::assertSame(['2026-07-28'], $result['supportedVersions']);
        self::assertSame(['tools' => ['listChanged' => false]], $result['capabilities']);
        self::assertIsString($result['instructions']);
        self::assertSame(3_600_000, $result['ttlMs']);
        self::assertSame('public', $result['cacheScope']);
        self::assertSame(['name' => 'phel', 'title' => 'Phel', 'version' => 'v-test'], $result['_meta']['io.modelcontextprotocol/serverInfo']);
    }

    public function test_tools_list_keeps_the_registry_order_and_is_cacheable(): void
    {
        $result = $this->resultOf($this->handler()->handle($this->request('tools/list')));

        self::assertSame('complete', $result['resultType']);
        self::assertSame(['echo', 'boom'], array_column($result['tools'], 'name'));
        self::assertSame('object', $result['tools'][0]['inputSchema']['type']);
        self::assertTrue($result['tools'][0]['annotations']['readOnlyHint']);
        self::assertSame(3_600_000, $result['ttlMs']);
    }

    #[DataProvider('provideLegacyVersions')]
    public function test_initialize_answers_the_requested_legacy_version_or_the_newest_one(string $requested, string $agreed): void
    {
        $result = $this->resultOf($this->handler()->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => $requested, 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']],
        ]));

        self::assertSame($agreed, $result['protocolVersion']);
        self::assertSame(['tools' => ['listChanged' => false]], $result['capabilities']);
        self::assertSame('phel', $result['serverInfo']['name']);
        self::assertArrayNotHasKey('resultType', $result);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLegacyVersions(): iterable
    {
        yield '2025-11-25' => ['2025-11-25', '2025-11-25'];
        yield '2025-06-18' => ['2025-06-18', '2025-06-18'];
        yield 'an older one' => ['2024-11-05', '2025-11-25'];
        yield 'the modern one, which has no initialize' => ['2026-07-28', '2025-11-25'];
    }

    public function test_a_legacy_session_serves_requests_without_meta_and_without_result_type(): void
    {
        $handler = $this->handler();
        $handler->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']]);

        self::assertNull($handler->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        $result = $this->resultOf($handler->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']));

        self::assertSame(['echo', 'boom'], array_column($result['tools'], 'name'));
        self::assertArrayNotHasKey('resultType', $result);
        self::assertArrayNotHasKey('ttlMs', $result);
    }

    public function test_a_legacy_session_still_rejects_an_unknown_meta_version(): void
    {
        $handler = $this->handler();
        $handler->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25']]);

        $error = $this->errorOf($handler->handle([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '1900-01-01']],
        ]));

        self::assertSame(-32022, $error['code']);
    }

    public function test_an_unknown_method_is_method_not_found_even_without_version_meta(): void
    {
        $error = $this->errorOf($this->handler()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'nope/nope']));

        self::assertSame(-32601, $error['code']);
    }

    public function test_ping_answers_an_empty_object(): void
    {
        $response = $this->handler()->handle(['jsonrpc' => '2.0', 'id' => 'p', 'method' => 'ping']);

        self::assertSame('{"jsonrpc":"2.0","id":"p","result":{}}', json_encode($response, JSON_THROW_ON_ERROR));
    }

    public function test_a_modern_ping_is_method_not_found(): void
    {
        self::assertSame(-32601, $this->errorOf($this->handler()->handle($this->request('ping')))['code']);
    }

    public function test_an_error_to_an_unreadable_id_carries_no_id(): void
    {
        $response = $this->handler()->handle(['jsonrpc' => '2.0', 'id' => null, 'method' => 'ping']);

        self::assertIsArray($response);
        self::assertArrayNotHasKey('id', $response);
        self::assertSame(-32600, $this->errorOf($response)['code']);
    }

    public function test_a_request_without_version_meta_outside_a_legacy_session_is_invalid_params(): void
    {
        $error = $this->errorOf($this->handler()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']));

        self::assertSame(-32602, $error['code']);
        self::assertStringContainsString('io.modelcontextprotocol/protocolVersion', (string) $error['message']);
    }

    public function test_a_modern_request_without_client_capabilities_is_invalid_params(): void
    {
        $error = $this->errorOf($this->handler()->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']],
        ]));

        self::assertSame(-32602, $error['code']);
        self::assertStringContainsString('clientCapabilities', (string) $error['message']);
    }

    public function test_an_unsupported_version_is_reported_with_the_supported_ones(): void
    {
        $error = $this->errorOf($this->handler()->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '1900-01-01', 'io.modelcontextprotocol/clientCapabilities' => []]],
        ]));

        self::assertSame(-32022, $error['code']);
        self::assertSame(['supported' => ['2026-07-28'], 'requested' => '1900-01-01'], $error['data']);
    }

    public function test_notifications_and_client_responses_get_no_answer(): void
    {
        $handler = $this->handler();

        self::assertNull($handler->handle(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 3]]));
        self::assertNull($handler->handle(['jsonrpc' => '2.0', 'method' => 'nope/nope']));
        self::assertNull($handler->handle(['jsonrpc' => '2.0', 'id' => 9, 'result' => []]));
    }

    /**
     * @param array<mixed>|string $message
     */
    #[DataProvider('provideInvalidRequests')]
    public function test_a_malformed_message_is_an_invalid_request(mixed $message): void
    {
        self::assertSame(-32600, $this->errorOf($this->handler()->handle($message))['code']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideInvalidRequests(): iterable
    {
        yield 'a batch' => [[['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']]];
        yield 'a scalar' => ['ping'];
        yield 'no jsonrpc member' => [['id' => 1, 'method' => 'ping']];
        yield 'a null id' => [['jsonrpc' => '2.0', 'id' => null, 'method' => 'ping']];
        yield 'no method' => [['jsonrpc' => '2.0', 'id' => 1]];
    }

    public function test_an_unknown_method_is_method_not_found(): void
    {
        self::assertSame(-32601, $this->errorOf($this->handler()->handle($this->request('nope/nope')))['code']);
    }

    public function test_an_unknown_tool_is_invalid_params(): void
    {
        $error = $this->errorOf($this->handler()->handle($this->request('tools/call', ['name' => 'nope'])));

        self::assertSame(-32602, $error['code']);
        self::assertStringStartsWith('Unknown tool: nope', $error['message']);
    }

    public function test_arguments_that_are_not_an_object_are_invalid_params(): void
    {
        $error = $this->errorOf($this->handler()->handle($this->request('tools/call', ['name' => 'echo', 'arguments' => ['a', 'b']])));

        self::assertSame(-32602, $error['code']);
    }

    public function test_a_tool_result_carries_structured_content_and_the_same_json_as_text(): void
    {
        $result = $this->resultOf($this->handler()->handle($this->request('tools/call', ['name' => 'echo', 'arguments' => ['text' => 'hi']])));

        self::assertSame('complete', $result['resultType']);
        self::assertFalse($result['isError']);
        self::assertSame(['text' => 'hi'], $result['structuredContent']);
        self::assertSame([['type' => 'text', 'text' => '{"text":"hi"}']], $result['content']);
    }

    public function test_an_invalid_argument_is_a_tool_error_the_model_can_act_on(): void
    {
        $result = $this->resultOf($this->handler()->handle($this->request('tools/call', ['name' => 'echo', 'arguments' => ['text' => 3]])));

        self::assertTrue($result['isError']);
        self::assertSame(['error' => 'Argument "text" must be a string.'], $result['structuredContent']);
    }

    public function test_an_unknown_argument_is_a_tool_error_naming_the_known_ones(): void
    {
        $result = $this->resultOf($this->handler()->handle($this->request('tools/call', ['name' => 'echo', 'arguments' => ['txt' => 'hi']])));

        self::assertTrue($result['isError']);
        self::assertSame(['error' => 'Unknown argument "txt" for tool "echo". Arguments: text.'], $result['structuredContent']);
    }

    public function test_a_tool_that_throws_is_a_tool_error(): void
    {
        $result = $this->resultOf($this->handler()->handle($this->request('tools/call', ['name' => 'boom'])));

        self::assertTrue($result['isError']);
        self::assertSame(['error' => 'The boom tool failed: kaboom'], $result['structuredContent']);
    }

    public function test_the_cancellation_token_reaches_the_tool(): void
    {
        $result = $this->resultOf($this->handler()->handle(
            $this->request('tools/call', ['name' => 'echo', 'arguments' => ['text' => 'hi']]),
            CancellationToken::from(static fn(): bool => true),
        ));

        self::assertSame(['text' => 'hi', 'cancelled' => true], $result['structuredContent']);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => ['_meta' => self::META, ...$params]];
    }

    private function handler(): McpRequestHandler
    {
        return new McpRequestHandler(new ToolRegistry([
            $this->tool('echo', static function (ToolArguments $arguments, CancellationToken $cancellation): ToolResult {
                $payload = ['text' => $arguments->requiredString('text')];

                return ToolResult::success($cancellation->isCancelled() ? $payload + ['cancelled' => true] : $payload);
            }, ['text' => ToolSchema::string('Text.')]),
            $this->tool('boom', static fn(): ToolResult => throw new RuntimeException('kaboom'), []),
        ]), 'v-test');
    }

    /**
     * @param Closure(ToolArguments, CancellationToken): ToolResult $call
     * @param array<string, array<string, mixed>>                   $properties
     */
    private function tool(string $name, Closure $call, array $properties): ToolInterface
    {
        return new readonly class($name, $call, $properties) implements ToolInterface {
            /**
             * @param Closure(ToolArguments, CancellationToken): ToolResult $call
             * @param array<string, array<string, mixed>>                   $properties
             */
            public function __construct(
                private string $name,
                private Closure $call,
                private array $properties,
            ) {}

            public function name(): string
            {
                return $this->name;
            }

            public function definition(): array
            {
                return [
                    'name' => $this->name,
                    'title' => $this->name,
                    'description' => $this->name,
                    'inputSchema' => ToolSchema::object($this->properties),
                    'annotations' => ToolSchema::annotations($this->name, true),
                ];
            }

            public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
            {
                return ($this->call)($arguments, $cancellation);
            }
        };
    }

    /**
     * @param array<string, mixed>|null $response
     *
     * @return array<string, mixed>
     */
    private function resultOf(?array $response): array
    {
        self::assertIsArray($response);
        self::assertSame('2.0', $response['jsonrpc']);
        self::assertArrayHasKey('result', $response, (string) json_encode($response));

        return (array) $response['result'];
    }

    /**
     * @param array<string, mixed>|null $response
     *
     * @return array<string, mixed>
     */
    private function errorOf(?array $response): array
    {
        self::assertIsArray($response);
        self::assertArrayHasKey('error', $response, (string) json_encode($response));

        return $response['error'];
    }
}
