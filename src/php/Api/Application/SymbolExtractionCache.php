<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;

use function array_keys;
use function hash;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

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
    /** @var array<string, array{string, array{namespace: string, namespaceLocation: Location|null, definitions: list<Definition>, references: array<string, list<Location>>, requires: array{aliases: array<string, string>, refers: array<string, string>}}}> */
    private static array $byFile = [];

    /**
     * @return array{namespace: string, namespaceLocation: Location|null, definitions: list<Definition>, references: array<string, list<Location>>, requires: array{aliases: array<string, string>, refers: array<string, string>}}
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

    /**
     * Forgets the files under the pass's roots that it no longer saw (deleted
     * or renamed). Files under other roots stay, for a caller that indexes
     * several projects in turn.
     *
     * @param list<string>        $roots real paths of the indexed directories
     * @param array<string, true> $seen
     */
    public static function retain(array $roots, array $seen): void
    {
        foreach (array_keys(self::$byFile) as $file) {
            if (isset($seen[$file])) {
                continue;
            }

            foreach ($roots as $root) {
                if (str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
                    unset(self::$byFile[$file]);
                    break;
                }
            }
        }
    }
}
