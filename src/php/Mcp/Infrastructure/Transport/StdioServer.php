<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Transport;

use JsonException;
use Phel\Mcp\Application\McpRequestHandler;
use Phel\Mcp\Domain\Protocol\JsonRpcError;
use Phel\Mcp\Domain\Tool\CancellationToken;
use Phel\Mcp\McpConfig;
use Phel\Shared\StandardError;

use function fflush;
use function fwrite;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function trim;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The MCP stdio transport: one JSON-RPC message per line in, one per line
 * out, until the client closes stdin. Requests are answered in order.
 *
 * Stdout carries nothing but protocol messages: everything the process
 * echoes while serving (project code printing while analysis loads it, a PHP
 * notice) goes to stderr, and replies are written straight to the stream.
 * A request the client cancels gets no reply.
 *
 * @internal
 */
final readonly class StdioServer
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(
        private McpRequestHandler $handler,
    ) {}

    /**
     * Serves until stdin closes or `$shutdown` records a termination signal.
     *
     * @param resource $input
     * @param resource $output
     */
    public function serve($input, $output, ?ServerShutdown $shutdown = null): void
    {
        $reader = new LineReader($input);
        $shutdown ??= new ServerShutdown(McpConfig::INPUT_CLOSED_GRACE_SECONDS);

        StandardError::redirectEcho(function () use ($reader, $output, $shutdown): void {
            $stop = static fn(): bool => $shutdown->signalled() !== null;
            while (($line = $reader->nextLine($stop)) !== null && !$stop()) {
                $this->serveLine($line, $reader, $output, $shutdown);
            }
        });
    }

    /**
     * @param resource $output
     */
    private function serveLine(string $line, LineReader $reader, $output, ServerShutdown $shutdown): void
    {
        if (trim($line) === '') {
            return;
        }

        try {
            $message = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            $this->write($output, McpRequestHandler::errorResponse(null, JsonRpcError::parseError($jsonException->getMessage())));

            return;
        }

        $id = is_array($message) ? ($message['id'] ?? null) : null;
        // Running work stops when the client cancels this request (no reply,
        // per the spec), on a termination signal, or once closed stdin's
        // grace is over (the reply then says the work was stopped).
        $cancelled = false;
        $cancellation = is_string($id) || is_int($id)
            ? CancellationToken::from(static function () use ($reader, $id, $shutdown, &$cancelled): bool {
                $cancelled = $cancelled || $reader->hasCancellation($id);
                if ($reader->isClosed()) {
                    $shutdown->noteInputClosed();
                }

                return $cancelled || $shutdown->stopsWork();
            })
            : CancellationToken::none();

        $shutdown->beginRequest();
        $response = $this->handler->handle($message, $cancellation);
        if ($response !== null && !$cancelled && $shutdown->signalled() === null) {
            $this->write($output, $response);
        }
    }

    /**
     * json_encode() escapes every newline inside strings, so a message never
     * spans two lines.
     *
     * @param resource             $output
     * @param array<string, mixed> $message
     */
    private function write($output, array $message): void
    {
        try {
            $json = json_encode($message, self::JSON_FLAGS);
        } catch (JsonException $jsonException) {
            $id = $message['id'] ?? null;
            $json = json_encode(McpRequestHandler::errorResponse(
                is_string($id) || is_int($id) ? $id : null,
                JsonRpcError::internalError('cannot encode the result: ' . $jsonException->getMessage()),
            ), self::JSON_FLAGS);
        }

        fwrite($output, $json . "\n");
        fflush($output);
    }
}
