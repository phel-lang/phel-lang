<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Transport;

use Closure;
use JsonException;
use ValueError;

use function feof;
use function fread;
use function is_array;
use function json_decode;
use function rtrim;
use function str_contains;
use function stream_select;
use function stream_set_blocking;
use function strpos;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * Newline-delimited messages from the client (MCP stdio transport). It owns
 * its buffer, so it can read ahead without blocking while a tool runs and
 * spot a `notifications/cancelled` for that request; the lines it read ahead
 * are still handed out in order afterwards.
 *
 * @internal
 */
final class LineReader
{
    private const int CHUNK_BYTES = 65_536;

    /** How often a wait for input checks whether the server must stop. */
    private const int WAIT_MICROSECONDS = 200_000;

    private string $buffer = '';

    private bool $eof = false;

    /**
     * stream_select() does not support every stream (php://memory); then
     * nothing is read ahead. How it behaves on Windows pipes is unverified,
     * so a read ahead never blocks: it reads only what is there.
     */
    private bool $canPoll = true;

    /**
     * @param resource $stream
     */
    public function __construct(
        private $stream,
    ) {}

    /**
     * The next line without its line ending, waiting until one arrives;
     * null once the client closed the stream, or once `$stop` says so.
     *
     * PHP retries a read a signal interrupts, so a blocking read would not
     * notice a termination signal until input arrived. Where the stream
     * supports select, the wait is a select with a timeout, checking `$stop`
     * between rounds; elsewhere it is a plain blocking read.
     *
     * @param (Closure(): bool)|null $stop
     */
    public function nextLine(?Closure $stop = null): ?string
    {
        while (true) {
            $newline = strpos($this->buffer, "\n");
            if ($newline !== false) {
                $line = substr($this->buffer, 0, $newline);
                $this->buffer = substr($this->buffer, $newline + 1);

                return rtrim($line, "\r");
            }

            if ($this->eof) {
                $line = $this->buffer;
                $this->buffer = '';

                return $line === '' ? null : rtrim($line, "\r");
            }

            if ($stop instanceof Closure && $stop()) {
                return null;
            }

            if (!$this->waitForInput($stop)) {
                $this->read();
            }
        }
    }

    /**
     * Reads what has arrived without blocking and tells whether a complete
     * line cancels the request with this id.
     */
    public function hasCancellation(int|string $requestId): bool
    {
        $this->poll();

        $offset = 0;
        while (($newline = strpos($this->buffer, "\n", $offset)) !== false) {
            $line = substr($this->buffer, $offset, $newline - $offset);
            $offset = $newline + 1;
            // A cheap filter before decoding; the method may arrive as `notifications\/cancelled`.
            if (str_contains($line, 'cancelled') && $this->cancels($line, $requestId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the client closed the stream, as far as reading ahead has seen.
     * Lines read before the end may still be waiting in the buffer.
     */
    public function isClosed(): bool
    {
        return $this->eof;
    }

    private function cancels(string $line, int|string $requestId): bool
    {
        try {
            $message = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return is_array($message)
            && ($message['method'] ?? null) === 'notifications/cancelled'
            && is_array($message['params'] ?? null)
            && ($message['params']['requestId'] ?? null) === $requestId;
    }

    private function poll(): void
    {
        if ($this->eof || !$this->canPoll) {
            return;
        }

        $read = [$this->stream];
        $write = null;
        $except = null;
        try {
            $ready = @stream_select($read, $write, $except, 0);
        } catch (ValueError) {
            $ready = false; // A stream with no select support, such as php://memory.
        }

        if ($ready === false) {
            $this->canPoll = false;

            return;
        }

        if ($ready > 0) {
            $this->readAvailable();
        }
    }

    /**
     * Waits a round for input and reads what arrived without blocking.
     *
     * @param (Closure(): bool)|null $stop
     *
     * @return bool false when select cannot serve the stream and a blocking read must
     */
    private function waitForInput(?Closure $stop): bool
    {
        if (!$this->canPoll) {
            return false;
        }

        $read = [$this->stream];
        $write = null;
        $except = null;
        try {
            $ready = @stream_select($read, $write, $except, 0, self::WAIT_MICROSECONDS);
        } catch (ValueError) {
            $ready = false;
        }

        if ($ready === false) {
            // A signal interrupting select also returns false: the caller
            // then sees `$stop`. Anything else means no select support.
            if (!$stop instanceof Closure || !$stop()) {
                $this->canPoll = false;

                return false;
            }

            return true;
        }

        if ($ready > 0) {
            $this->readAvailable();
        }

        return true;
    }

    /**
     * A read that returns at once: select may report a stream ready that has
     * nothing to read, and a blocking read would then stall the deadline loop
     * it runs in.
     */
    private function readAvailable(): void
    {
        stream_set_blocking($this->stream, false);
        try {
            $chunk = @fread($this->stream, self::CHUNK_BYTES);
        } finally {
            stream_set_blocking($this->stream, true);
        }

        if ($chunk !== false && $chunk !== '') {
            $this->buffer .= $chunk;
        } elseif (feof($this->stream)) {
            $this->eof = true;
        }
    }

    private function read(): void
    {
        $chunk = @fread($this->stream, self::CHUNK_BYTES);
        if ($chunk === false || $chunk === '') {
            // A blocking read returns nothing only at the end of the stream.
            $this->eof = true;

            return;
        }

        $this->buffer .= $chunk;
    }
}
