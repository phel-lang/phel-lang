<?php

declare(strict_types=1);

namespace Phel\Mcp\Domain\Tool;

use function json_encode;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * What a `tools/call` returns. The payload goes out twice: as
 * `structuredContent` and serialized in one text block, which the spec asks
 * for so a client that ignores structured content still sees it.
 *
 * The payload is always a JSON object: revisions up to 2025-11-25 type
 * `structuredContent` as an object, so a list travels under a named key.
 *
 * @internal
 */
final readonly class ToolResult
{
    /**
     * @param array<string, mixed> $payload
     */
    private function __construct(
        public array $payload,
        public bool $isError,
    ) {}

    /**
     * @param array<string, mixed> $payload
     */
    public static function success(array $payload): self
    {
        return new self($payload, false);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function failure(array $payload): self
    {
        return new self($payload, true);
    }

    public static function failureMessage(string $message): self
    {
        return new self(['error' => $message], true);
    }

    /**
     * @return array{content: list<array{type: string, text: string}>, structuredContent: array<string, mixed>|object, isError: bool}
     */
    public function toArray(): array
    {
        // An empty PHP array encodes as `[]`; the payload must stay an object.
        $structured = $this->payload === [] ? (object) [] : $this->payload;

        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($structured, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ]],
            'structuredContent' => $structured,
            'isError' => $this->isError,
        ];
    }
}
