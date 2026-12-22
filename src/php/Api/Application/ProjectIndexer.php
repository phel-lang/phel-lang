<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Domain\ProjectIndexerInterface;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Munge;

use function file_get_contents;
use function is_dir;
use function realpath;
use function strpos;
use function substr;
use function trim;

/**
 * Walks a list of source directories, reads every .phel file and aggregates
 * Definitions and references into a ProjectIndex.
 *
 * Caching hook: results could be keyed on a file-hash -> Definition mapping and
 * stored under `.phel/api-index-cache/`. For v1 we re-index from scratch.
 *
 * @internal
 */
final readonly class ProjectIndexer implements ProjectIndexerInterface
{
    /**
     * @param list<string> $excludedDirs directory names, relative to each
     *                                   indexed root, whose subtrees are skipped
     */
    public function __construct(
        private SymbolExtractor $extractor,
        private array $excludedDirs = [],
    ) {}

    public function index(array $srcDirs): ProjectIndex
    {
        /** @var array<string, Definition> $definitions */
        $definitions = [];
        /** @var array<string, list<Location>> $references */
        $references = [];
        /** @var array<string, Location> $namespaceLocations */
        $namespaceLocations = [];
        /** @var array<string, array{aliases: array<string, string>, refers: array<string, string>}> $namespaceRequires */
        $namespaceRequires = [];
        $files = [];
        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<string> $roots */
        $roots = [];

        foreach ($srcDirs as $dir) {
            $real = realpath($dir);
            if ($real === false) {
                continue;
            }

            if (!is_dir($real)) {
                continue;
            }

            $roots[] = $real;

            foreach (PhelFileIterator::iterate($real, $this->excludedPrefixesFor($real)) as $file) {
                $contents = @file_get_contents($file);
                if ($contents === false) {
                    continue;
                }

                $seen[$file] = true;

                $result = SymbolExtractionCache::extract($this->extractor, $contents, $file);

                foreach ($result['definitions'] as $definition) {
                    $definitions[$definition->fullName()] = $definition;
                }

                if ($result['namespace'] !== '' && $result['namespaceLocation'] instanceof Location) {
                    $namespaceLocations[Munge::canonicalNs($result['namespace'])] = $result['namespaceLocation'];
                    $namespaceRequires[Munge::canonicalNs($result['namespace'])] = $result['requires'];
                }

                $files[] = $result;
            }
        }

        foreach ($files as $result) {
            $namespace = Munge::canonicalNs($result['namespace']);
            $requires = $result['namespaceLocation'] instanceof Location ? null : $namespaceRequires[$namespace] ?? null;
            foreach ($result['references'] as $sourceKey => $locations) {
                // `app\calc/add` and `app.calc/add` name one function.
                $key = Munge::canonicalNs($requires === null ? $sourceKey : $this->throughRequires($sourceKey, $namespace, $requires));
                $references[$key] = [...$references[$key] ?? [], ...$locations];
            }
        }

        SymbolExtractionCache::retain($roots, $seen);

        return new ProjectIndex($definitions, $references, $namespaceLocations, $namespaceRequires);
    }

    /**
     * A file that starts with `in-ns` uses the aliases and `:refer`s of the file
     * with the `ns` form.
     *
     * @param array{aliases: array<string, string>, refers: array<string, string>} $requires
     */
    private function throughRequires(string $key, string $ownNamespace, array $requires): string
    {
        $slash = strpos($key, '/');
        if ($slash === false) {
            return $key;
        }

        $namespace = substr($key, 0, $slash);
        $name = substr($key, $slash + 1);
        if (Munge::canonicalNs($namespace) === $ownNamespace) {
            return ($requires['refers'][$name] ?? $namespace) . '/' . $name;
        }

        return ($requires['aliases'][$namespace] ?? $namespace) . '/' . $name;
    }

    /**
     * The excluded directory names resolved against one root, as absolute path
     * prefixes. A name that does not exist under this root contributes nothing.
     *
     * @return list<string>
     */
    private function excludedPrefixesFor(string $root): array
    {
        $prefixes = [];
        foreach ($this->excludedDirs as $dir) {
            $dir = trim($dir, '/' . DIRECTORY_SEPARATOR);
            if ($dir !== '') {
                $prefixes[] = $root . DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR;
            }
        }

        return $prefixes;
    }
}
