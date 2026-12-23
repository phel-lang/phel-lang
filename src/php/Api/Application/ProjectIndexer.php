<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Generator;
use Phel\Api\Domain\ProjectIndexerInterface;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\Location;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Munge;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function file_get_contents;
use function is_dir;
use function realpath;
use function stat;
use function str_starts_with;
use function trim;

/**
 * Walks a list of source directories, reads every .phel file and aggregates
 * Definitions and references into a ProjectIndex.
 *
 * Caching hook: results could be keyed on a file-hash -> Definition mapping and
 * stored under `.phel/api-index-cache/`. For v1 we re-index from scratch.
 *
 * @phpstan-import-type Extraction from SymbolExtractor
 * @phpstan-import-type Requires from SymbolExtractor
 *
 * @internal
 */
final readonly class ProjectIndexer implements ProjectIndexerInterface
{
    /** `untitled:Untitled-1` */
    private const string NEW_DOCUMENT = 'untitled:';

    /**
     * @param list<string> $excludedDirs directory names, relative to each
     *                                   indexed root, whose subtrees are skipped
     */
    public function __construct(
        private SymbolExtractor $extractor,
        private array $excludedDirs = [],
    ) {}

    public function index(array $srcDirs, array $openTexts = []): ProjectIndex
    {
        /** @var array<string, Definition> $definitions */
        $definitions = [];
        /** @var array<string, Location> $namespaceLocations */
        $namespaceLocations = [];
        /** @var array<string, Requires> $namespaceRequires */
        $namespaceRequires = [];
        $extractions = [];
        /** @var array<string, true> $seen */
        $seen = [];
        $unread = new UnreadSourceCollector();
        $roots = $this->roots($srcDirs);
        $files = $this->files($roots, $openTexts);

        foreach ($files as $real => $file) {
            $contents = $openTexts[$real] ?? @file_get_contents($file);
            if ($contents === false) {
                continue;
            }

            $seen[$file] = true;
            $result = SymbolExtractionCache::extract($this->extractor, $contents, $file);
            $unread->add($file, $contents, $result);
            if ($result['isNamespaceUnread']) {
                continue;
            }

            foreach ($result['definitions'] as $definition) {
                $definitions[$definition->fullName()] = $definition;
            }

            if ($result['namespace'] !== '' && $result['namespaceLocation'] instanceof Location) {
                $namespaceLocations[Munge::canonicalNs($result['namespace'])] = $result['namespaceLocation'];
                $namespaceRequires[Munge::canonicalNs($result['namespace'])] = $result['requires'];
            }

            $extractions[] = $result;
        }

        SymbolExtractionCache::retain($roots, $seen);

        return new ProjectIndex(
            $definitions,
            $this->references($extractions, $namespaceRequires, $definitions),
            $namespaceLocations,
            $namespaceRequires,
            $unread->sources($namespaceRequires),
            array_keys($files),
        );
    }

    /**
     * @param list<string> $srcDirs
     *
     * @return list<string>
     */
    private function roots(array $srcDirs): array
    {
        $roots = [];
        foreach ($srcDirs as $dir) {
            $real = realpath($dir);
            if ($real !== false && is_dir($real)) {
                $roots[] = $real;
            }
        }

        return $roots;
    }

    /**
     * Each file once, also when a link or a second root leads to it, and the open
     * documents that nobody saved yet.
     *
     * @param list<string>          $roots
     * @param array<string, string> $openTexts by real path
     *
     * @return array<string, string> the path to read and to show, by real path
     */
    private function files(array $roots, array $openTexts): array
    {
        $files = [];
        foreach (array_keys($openTexts) as $document) {
            // First, since a copy in a new document must not hide the original.
            if (str_starts_with($document, self::NEW_DOCUMENT)) {
                $files[$document] = $document;
            }
        }

        foreach ($roots as $root) {
            foreach (PhelFileIterator::iterate($root, $this->excludedPrefixesFor($root)) as $file) {
                $real = realpath($file);
                $files[$real === false ? $file : $real] ??= $file;
            }
        }

        foreach (array_keys(array_diff_key($openTexts, $files)) as $document) {
            if (array_any($roots, fn(string $root): bool => PhelFileIterator::covers($root, $document, $this->excludedPrefixesFor($root)))) {
                $files = [...$this->withoutOtherSpelling($files, $document), $document => $document];
            }
        }

        return $files;
    }

    /**
     * On a disk that ignores case, `Main.phel` is the file `main.phel`.
     *
     * @param array<string, string> $files
     *
     * @return array<string, string>
     */
    private function withoutOtherSpelling(array $files, string $document): array
    {
        $identity = $this->identityOf($document);

        return $identity === null ? $files : array_filter($files, fn(string $file): bool => $this->identityOf($file) !== $identity);
    }

    private function identityOf(string $file): ?string
    {
        $stat = @stat($file);

        return $stat === false ? null : $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * @param list<Extraction>          $extractions
     * @param array<string, Requires>   $namespaceRequires
     * @param array<string, Definition> $definitions
     *
     * @return array<string, list<Location>>
     */
    private function references(array $extractions, array $namespaceRequires, array $definitions): array
    {
        $references = [];
        $table = new DefinitionTable($definitions);
        foreach ($extractions as $result) {
            foreach ($this->places($result, $namespaceRequires, $table) as $key => $locations) {
                $references[$key] = [...$references[$key] ?? [], ...$locations];
            }
        }

        return $references;
    }

    /**
     * @param Extraction              $extraction
     * @param array<string, Requires> $namespaceRequires
     *
     * @return Generator<string, list<Location>>
     */
    private function places(array $extraction, array $namespaceRequires, DefinitionTable $table): Generator
    {
        $namespace = Munge::canonicalNs($extraction['namespace']);
        $names = new RequiredNames($namespace, $extraction['namespaceLocation'] instanceof Location ? null : $namespaceRequires[$namespace] ?? null);
        $uses = $extraction['uses'];
        foreach ($uses['names'] as $key => $locations) {
            $name = $names->resolve($key);
            $type = $table->typeOfClass($name);
            yield $type instanceof Definition ? DefinitionTable::keyOf($type) : $name => $locations;
        }

        foreach ($uses['types'] as $key => $locations) {
            $type = $table->type($names->resolve($key));
            if ($type instanceof Definition) {
                yield DefinitionTable::keyOf($type) => $locations;
            }
        }

        foreach ($uses['methods'] as $protocol => $methods) {
            foreach ($methods as $name => $locations) {
                $method = $table->method($names->resolve($protocol), $name);
                if ($method instanceof Definition) {
                    yield DefinitionTable::keyOf($method) => $locations;
                }
            }
        }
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
