<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;

use function hash;

/**
 * What `SymbolExtractor` found in each file, keyed by path and content hash,
 * for the life of the process. A long-lived caller that rebuilds the project
 * index (the MCP server, api-daemon, the LSP) re-extracts only the files that
 * changed; the rest cost a read and a hash. Extraction reads source only, so
 * the same content always gives the same result.
 *
 * @internal
 */
final class SymbolExtractionCache
{
    /** @var array<string, array{string, array{namespace: string, namespaceLocation: Location|null, definitions: list<Definition>, references: array<string, list<Location>>}}> */
    private static array $byFile = [];

    /**
     * @return array{namespace: string, namespaceLocation: Location|null, definitions: list<Definition>, references: array<string, list<Location>>}
     */
    public static function extract(SymbolExtractor $extractor, string $contents, string $file): array
    {
        $hash = hash('xxh128', $contents);
        $cached = self::$byFile[$file] ?? null;
        if ($cached !== null && $cached[0] === $hash) {
            return $cached[1];
        }

        $result = $extractor->extract($contents, $file);
        self::$byFile[$file] = [$hash, $result];

        return $result;
    }
}
