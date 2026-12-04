<?php

declare(strict_types=1);

namespace Phel\Nrepl\Domain\Bencode;

use function is_array;
use function strlen;
use function substr;

/**
 * Stateful decoder for stream-oriented bencode consumption.
 *
 * Accumulates arbitrary byte chunks and yields complete messages
 * as they become available. Leaves partial suffixes in the buffer
 * until the next chunk arrives. After malformed input it refuses every
 * later chunk: the bytes that follow cannot be trusted to start a frame.
 *
 * @internal
 */
final class BencodeStreamDecoder
{
    private string $buffer = '';

    private ?BencodeException $pendingError = null;

    private bool $hasNewInput = false;

    private int $bytesSinceMessage = 0;

    private bool $failed = false;

    private readonly BencodeDecoder $decoder;

    public function __construct(?BencodeDecoder $decoder = null)
    {
        $this->decoder = $decoder ?? new BencodeDecoder();
    }

    public function feed(string $chunk): void
    {
        if ($this->failed) {
            throw BencodeException::inputAfterInvalidMessage();
        }

        if ($chunk === '') {
            return;
        }

        if ($this->bytesSinceMessage + strlen($chunk) > 16 * 1024 * 1024) {
            $this->fail();
            throw BencodeException::bufferLimitExceeded();
        }

        $this->buffer .= $chunk;
        $this->bytesSinceMessage += strlen($chunk);
        $this->hasNewInput = true;
    }

    /**
     * Pop all complete messages currently in the buffer.
     *
     * @return list<array<array-key, mixed>>
     */
    public function drain(): array
    {
        if ($this->pendingError instanceof BencodeException) {
            $exception = $this->pendingError;
            $this->pendingError = null;
            throw $exception;
        }

        if ($this->failed) {
            throw BencodeException::inputAfterInvalidMessage();
        }

        if (!$this->hasNewInput) {
            return [];
        }

        $this->hasNewInput = false;
        $messages = [];

        while ($this->buffer !== '') {
            try {
                // An nREPL message is a dictionary. Lists and empty
                // dictionaries both decode to `[]`, so check the frame's
                // first byte rather than the decoded value.
                if ($this->buffer[0] !== 'd') {
                    throw BencodeException::notADictionary($this->buffer[0]);
                }

                [$value, $consumed] = $this->decoder->decodeWithLength($this->buffer);

                if ($consumed <= 0 || $consumed > strlen($this->buffer)) {
                    break;
                }

                if (!is_array($value)) {
                    throw BencodeException::notADictionary($this->buffer[0]);
                }

                $messages[] = $value;
                $this->buffer = substr($this->buffer, $consumed);
                $this->bytesSinceMessage = strlen($this->buffer);
            } catch (BencodeException $exception) {
                if ($exception->isIncomplete()) {
                    break;
                }

                $this->fail();
                if ($messages !== []) {
                    $this->pendingError = $exception;
                    break;
                }

                throw $exception;
            }
        }

        return $messages;
    }

    public function buffer(): string
    {
        return $this->buffer;
    }

    private function fail(): void
    {
        $this->failed = true;
        $this->buffer = '';
    }
}
