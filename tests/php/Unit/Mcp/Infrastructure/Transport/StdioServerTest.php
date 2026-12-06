<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Infrastructure\Transport;

use Phel\Mcp\Application\McpRequestHandler;
use Phel\Mcp\Application\Tool\ToolSchema;
use Phel\Mcp\Application\ToolRegistry;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Mcp\Domain\Tool\ToolInterface;
use Phel\Mcp\Domain\Tool\ToolResult;
use Phel\Mcp\Infrastructure\Transport\LineReader;
use Phel\Mcp\Infrastructure\Transport\StdioServer;
use PHPUnit\Framework\TestCase;

use function array_map;
use function explode;
use function fopen;
use function fwrite;
use function json_decode;
use function rewind;
use function stream_get_contents;
use function trim;

use const JSON_THROW_ON_ERROR;

final class StdioServerTest extends TestCase
{
    private const string META = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}';

    public function test_it_answers_one_line_per_request_and_keeps_going_after_a_parse_error(): void
    {
        $lines = $this->serve(
            '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{' . self::META . '}}' . "\r\n"
            . "\n"
            . "not json\n"
            . '{"jsonrpc":"2.0","method":"notifications/initialized"}' . "\n"
            . '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{' . self::META . ',"name":"echo","arguments":{"text":"a\nb"}}}',
        );

        self::assertCount(3, $lines);
        self::assertSame(1, $lines[0]['id']);
        self::assertArrayNotHasKey('id', $lines[1]);
        self::assertSame(-32700, $lines[1]['error']['code']);
        self::assertSame(['text' => "a\nb"], $lines[2]['result']['structuredContent']);
    }

    public function test_echo_while_serving_never_reaches_the_protocol_stream(): void
    {
        $this->expectOutputString('');

        $lines = $this->serve('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{' . self::META . ',"name":"echo","arguments":{"text":"x","shout":true}}}' . "\n");

        self::assertCount(1, $lines);
        self::assertSame(['text' => 'x'], $lines[0]['result']['structuredContent']);
    }

    public function test_a_cancelled_request_gets_no_reply(): void
    {
        $lines = $this->serve(
            '{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{' . self::META . ',"name":"echo","arguments":{"text":"slow","waitForCancel":true}}}' . "\n"
            . '{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":7,"reason":"user"}}' . "\n"
            . '{"jsonrpc":"2.0","id":8,"method":"tools/list","params":{' . self::META . '}}' . "\n",
        );

        self::assertCount(1, $lines);
        self::assertSame(8, $lines[0]['id']);
    }

    public function test_the_reader_spots_a_cancellation_only_for_its_request(): void
    {
        $reader = new LineReader($this->stream('{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":"a"}}' . "\nlast"));

        self::assertSame('{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":"a"}}', $reader->nextLine());
        self::assertSame('last', $reader->nextLine());
        self::assertNull($reader->nextLine());

        $ahead = new LineReader($this->stream('{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":"a"}}' . "\n"));
        $ahead->nextLine();
        self::assertFalse($ahead->hasCancellation('a'));

        $pending = new LineReader($this->stream("{}\n" . '{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":"a"}}' . "\n"));
        $pending->nextLine();
        self::assertTrue($pending->hasCancellation('a'));
        self::assertFalse($pending->hasCancellation('b'));
        self::assertFalse($pending->hasCancellation(1));

        $escaped = new LineReader($this->stream("{}\n" . '{"jsonrpc":"2.0","method":"notifications\\/cancelled","params":{"requestId":1}}' . "\n"));
        $escaped->nextLine();
        self::assertTrue($escaped->hasCancellation(1));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serve(string $input): array
    {
        $output = $this->stream('');
        $this->server()->serve($this->stream($input), $output);
        rewind($output);
        $written = trim((string) stream_get_contents($output));

        return $written === '' ? [] : array_map(
            static fn(string $line): mixed => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            explode("\n", $written),
        );
    }

    /**
     * @return resource
     */
    private function stream(string $contents)
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    private function server(): StdioServer
    {
        $echo = new class() implements ToolInterface {
            public function name(): string
            {
                return 'echo';
            }

            public function definition(): array
            {
                return [
                    'name' => 'echo',
                    'title' => 'Echo',
                    'description' => 'Echo',
                    'inputSchema' => ToolSchema::object([
                        'text' => ToolSchema::string('Text.'),
                        'shout' => ['type' => 'boolean'],
                        'waitForCancel' => ['type' => 'boolean'],
                    ]),
                    'annotations' => ToolSchema::annotations('Echo', true),
                ];
            }

            public function call(ToolArguments $arguments, CancellationToken $cancellation): ToolResult
            {
                if ($arguments->has('shout')) {
                    echo "noise on stdout\n";
                }

                if ($arguments->has('waitForCancel')) {
                    $this->assertCancelled($cancellation);
                }

                return ToolResult::success(['text' => $arguments->requiredString('text')]);
            }

            private function assertCancelled(CancellationToken $cancellation): void
            {
                TestCase::assertTrue($cancellation->isCancelled());
            }
        };

        return new StdioServer(new McpRequestHandler(new ToolRegistry([$echo]), 'v-test'));
    }
}
