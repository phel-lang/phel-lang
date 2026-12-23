<?php

declare(strict_types=1);

namespace Phel\Shared\Api;

use Phel\Shared\Munge;

use function array_filter;
use function array_find;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function str_ends_with;

/**
 * Immutable symbol table keyed by `namespace/name`.
 *
 * Caching hook: a future implementation can key this by file-hash via
 * `ProjectIndexer` so that incremental reindexing avoids redoing parses
 * for unchanged files. For v1 the index is built from scratch each time.
 *
 * @phpstan-import-type SerializedDefinition from Definition
 * @phpstan-import-type SerializedLocation from Location
 */
final readonly class ProjectIndex
{
    /**
     * @param array<string, Definition>                                                                                            $definitions        keyed by `namespace/name`
     * @param array<string, list<Location>>                                                                                        $references         keyed by `namespace/name`
     * @param array<string, Location>                                                                                              $namespaceLocations `ns` declaration sites, keyed by canonical (dotted) namespace
     * @param array<string, array{aliases: array<string, string>, refers: array<string, string>, imports?: array<string, string>}> $namespaceRequires  each namespace's `:as` aliases and `:refer` names, mapped to the required namespace, and its `:use` names, mapped to the PHP class; not serialized
     * @param list<UnreadSource>                                                                                                   $unread             what a rename has to look at, because a form is broken; not serialized
     * @param list<string>                                                                                                         $files              real paths, and the names of the documents without a file; not serialized
     */
    public function __construct(
        public array $definitions,
        public array $references = [],
        public array $namespaceLocations = [],
        public array $namespaceRequires = [],
        public array $unread = [],
        public array $files = [],
    ) {}

    /**
     * @return list<string>
     */
    public function namespaces(): array
    {
        $namespaces = [];
        $seen = [];
        foreach ($this->definitions as $def) {
            $namespaces[] = $def->namespace;
            $seen[Munge::canonicalNs($def->namespace)] = true;
        }

        foreach (array_keys($this->namespaceLocations) as $namespace) {
            // keys are canonical, a definition namespace may spell the same one with backslashes
            if (!isset($seen[$namespace])) {
                $namespaces[] = $namespace;
            }
        }

        return array_values(array_unique($namespaces));
    }

    /**
     * Resolve a namespace identifier to the location of its `ns` declaration.
     * Namespaces reach here in either spelling, so canonicalise before lookup.
     */
    public function namespaceLocation(string $namespace): ?Location
    {
        return $this->namespaceLocations[Munge::canonicalNs($namespace)] ?? null;
    }

    /**
     * A file that may use the definition at a place that is not in `references`,
     * because one of its forms is broken.
     */
    public function unreadUseOf(Definition $definition): ?UnreadSource
    {
        $namespace = Munge::canonicalNs($definition->namespace);

        return array_find(
            $this->unread,
            fn(UnreadSource $source): bool => $source->mayUse($namespace, $definition->name, $this->placesOf($definition->name, $source->uri), $definition->isType()),
        );
    }

    /**
     * @return list<Definition>
     */
    public function definitionsInNamespace(string $namespace): array
    {
        $result = array_filter(
            $this->definitions,
            static fn(Definition $d): bool => $d->namespace === $namespace,
        );

        return array_values($result);
    }

    public function countDefinitions(): int
    {
        return count($this->definitions);
    }

    public function countNamespaces(): int
    {
        return count($this->namespaces());
    }

    /**
     * @return array{
     *     namespaces: int,
     *     definitions: int,
     *     symbols: array<string, SerializedDefinition>,
     *     references: array<string, list<SerializedLocation>>,
     *     namespaceLocations: array<string, SerializedLocation>,
     * }
     */
    public function toArray(): array
    {
        $symbols = [];
        foreach ($this->definitions as $key => $def) {
            $symbols[$key] = $def->toArray();
        }

        $references = [];
        foreach ($this->references as $key => $locations) {
            $references[$key] = array_map(
                static fn(Location $loc): array => $loc->toArray(),
                $locations,
            );
        }

        $namespaceLocations = [];
        foreach ($this->namespaceLocations as $namespace => $location) {
            $namespaceLocations[$namespace] = $location->toArray();
        }

        return [
            'namespaces' => $this->countNamespaces(),
            'definitions' => $this->countDefinitions(),
            'symbols' => $symbols,
            'references' => $references,
            'namespaceLocations' => $namespaceLocations,
        ];
    }

    /**
     * @return array<string, true> `line:column` of every use of a name, whatever namespace it is of
     */
    private function placesOf(string $name, string $uri): array
    {
        $places = [];
        foreach ($this->references as $key => $locations) {
            if ($key !== $name && !str_ends_with($key, '/' . $name)) {
                continue;
            }

            foreach ($locations as $location) {
                if ($location->uri === $uri) {
                    $places[$location->line . ':' . $location->col] = true;
                }
            }
        }

        return $places;
    }
}
