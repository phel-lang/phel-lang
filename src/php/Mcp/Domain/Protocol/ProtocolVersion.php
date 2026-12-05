<?php

declare(strict_types=1);

namespace Phel\Mcp\Domain\Protocol;

use function in_array;

/**
 * The MCP revisions the server speaks. The spec calls a server that serves
 * both eras "dual-era": a `2026-07-28` client sends its version in the
 * `_meta` of every request and opens with `server/discover`; a client of an
 * earlier revision opens with the `initialize` handshake.
 *
 * @internal
 */
final class ProtocolVersion
{
    public const string LATEST = '2026-07-28';

    public const string LATEST_LEGACY = '2025-11-25';

    /** Revisions served statelessly, version and capabilities in each request's `_meta`. */
    public const array MODERN = [self::LATEST];

    /** Revisions served after an `initialize` handshake, newest first. */
    public const array LEGACY = [self::LATEST_LEGACY, '2025-06-18'];

    public const string META_PROTOCOL_VERSION = 'io.modelcontextprotocol/protocolVersion';

    public const string META_CLIENT_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';

    public const string META_SERVER_INFO = 'io.modelcontextprotocol/serverInfo';

    public static function isModern(string $version): bool
    {
        return in_array($version, self::MODERN, true);
    }

    /**
     * The version an `initialize` answer carries: the requested one when the
     * server supports it, else the newest legacy one. The 2025-11-25
     * lifecycle requires a supported version here, not an error.
     */
    public static function negotiateLegacy(string $requested): string
    {
        return in_array($requested, self::LEGACY, true) ? $requested : self::LATEST_LEGACY;
    }
}
