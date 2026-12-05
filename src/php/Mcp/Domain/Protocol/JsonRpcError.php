<?php

declare(strict_types=1);

namespace Phel\Mcp\Domain\Protocol;

use RuntimeException;

/**
 * A JSON-RPC error response. Thrown while handling a request and turned into
 * the `error` member of the reply.
 *
 * @internal
 */
final class JsonRpcError extends RuntimeException
{
    public const int PARSE_ERROR = -32700;

    public const int INVALID_REQUEST = -32600;

    public const int METHOD_NOT_FOUND = -32601;

    public const int INVALID_PARAMS = -32602;

    public const int INTERNAL_ERROR = -32603;

    public const int UNSUPPORTED_PROTOCOL_VERSION = -32022;

    /**
     * @param array<string, mixed>|null $data
     */
    private function __construct(
        int $code,
        string $message,
        public readonly ?array $data = null,
    ) {
        parent::__construct($message, $code);
    }

    public static function parseError(string $detail): self
    {
        return new self(self::PARSE_ERROR, 'Parse error: ' . $detail);
    }

    public static function invalidRequest(string $detail): self
    {
        return new self(self::INVALID_REQUEST, 'Invalid request: ' . $detail);
    }

    public static function methodNotFound(string $method): self
    {
        return new self(self::METHOD_NOT_FOUND, 'Method not found: ' . $method);
    }

    public static function invalidParams(string $detail): self
    {
        return new self(self::INVALID_PARAMS, $detail);
    }

    public static function internalError(string $detail): self
    {
        return new self(self::INTERNAL_ERROR, 'Internal error: ' . $detail);
    }

    public static function unsupportedProtocolVersion(string $requested): self
    {
        // Only the versions a request may name in `_meta`: the legacy ones
        // are reachable through `initialize` alone.
        return new self(self::UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported protocol version', [
            'supported' => ProtocolVersion::MODERN,
            'requested' => $requested,
        ]);
    }

    /**
     * @return array{code: int, message: string, data?: array<string, mixed>}
     */
    public function toArray(): array
    {
        $error = ['code' => $this->getCode(), 'message' => $this->getMessage()];
        if ($this->data !== null) {
            $error['data'] = $this->data;
        }

        return $error;
    }
}
